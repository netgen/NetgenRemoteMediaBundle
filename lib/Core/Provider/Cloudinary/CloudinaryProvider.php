<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Core\Provider\Cloudinary;

use Cloudinary\Configuration\TagConfig;
use Doctrine\ORM\EntityManagerInterface;
use Netgen\RemoteMedia\API\Factory\DateTime as DateTimeFactoryInterface;
use Netgen\RemoteMedia\API\Search\Query;
use Netgen\RemoteMedia\API\Search\Result;
use Netgen\RemoteMedia\API\Upload\ResourceStruct;
use Netgen\RemoteMedia\API\Values\AuthenticatedRemoteResource;
use Netgen\RemoteMedia\API\Values\AuthToken;
use Netgen\RemoteMedia\API\Values\Folder;
use Netgen\RemoteMedia\API\Values\RemoteResource;
use Netgen\RemoteMedia\API\Values\RemoteResourceLocation;
use Netgen\RemoteMedia\API\Values\RemoteResourceVariation;
use Netgen\RemoteMedia\API\Values\StatusData;
use Netgen\RemoteMedia\Core\AbstractProvider;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\Resolver\UploadOptions as UploadOptionsResolver;
use Netgen\RemoteMedia\Core\Resolver\Variation as VariationResolver;
use Netgen\RemoteMedia\Core\Transformation\Registry as TransformationRegistry;
use Netgen\RemoteMedia\Exception\Cloudinary\InvalidRemoteIdException;
use Netgen\RemoteMedia\Exception\RemoteResourceNotFoundException;
use Psr\Log\LoggerInterface;

use function array_map;
use function array_merge;
use function basename;
use function count;
use function pathinfo;
use function preg_match;
use function sprintf;
use function str_replace;

use const PATHINFO_FILENAME;

final class CloudinaryProvider extends AbstractProvider
{
    public const string FOLDER_MODE_FIXED = 'fixed';

    public const string FOLDER_MODE_DYNAMIC = 'dynamic';

    private const string IDENTIFIER = 'cloudinary';

    public function __construct(
        TransformationRegistry $registry,
        VariationResolver $variationsResolver,
        EntityManagerInterface $entityManager,
        private readonly GatewayInterface $gateway,
        DateTimeFactoryInterface $datetimeFactory,
        private readonly UploadOptionsResolver $uploadOptionsResolver,
        array $namedRemoteResources,
        array $namedRemoteResourceLocations,
        private readonly string $folderMode,
        ?LoggerInterface $logger = null,
        bool $shouldDeleteFromRemote = false,
    ) {
        parent::__construct(
            $registry,
            $variationsResolver,
            $entityManager,
            $datetimeFactory,
            $namedRemoteResources,
            $namedRemoteResourceLocations,
            $logger,
            $shouldDeleteFromRemote,
        );
    }

    #[\Override]
    public function getIdentifier(): string
    {
        return self::IDENTIFIER;
    }

    #[\Override]
    public function supportsFolders(): bool
    {
        return true;
    }

    #[\Override]
    public function supportsDelete(): bool
    {
        return true;
    }

    #[\Override]
    public function supportsTags(): bool
    {
        return true;
    }

    #[\Override]
    public function supportsProtectedResources(): bool
    {
        return $this->gateway->isEncryptionEnabled();
    }

    #[\Override]
    public function status(): StatusData
    {
        return $this->gateway->usage();
    }

    #[\Override]
    public function getSupportedTypes(): array
    {
        return RemoteResource::SUPPORTED_TYPES;
    }

    #[\Override]
    public function getSupportedVisibilities(): array
    {
        if (!$this->gateway->isEncryptionEnabled()) {
            return [RemoteResource::VISIBILITY_PUBLIC];
        }

        return RemoteResource::SUPPORTED_VISIBILITIES;
    }

    #[\Override]
    public function count(): int
    {
        return $this->gateway->countResources();
    }

    /**
     * Loads the resource by its asset ID. A legacy remote ID (`type|resource_type|public_id`) is deprecated,
     * it's resolved by the public ID, so it finds whatever resource has the public ID now.
     *
     * @throws RemoteResourceNotFoundException
     */
    #[\Override]
    public function loadFromRemote(string $remoteId): RemoteResource
    {
        if (!CloudinaryRemoteId::isLegacyRemoteId($remoteId)) {
            return $this->gateway->getByAssetId($remoteId);
        }

        try {
            $resource = $this->gateway->get(
                CloudinaryRemoteId::fromRemoteId($remoteId, $this->folderMode),
            );
        } catch (InvalidRemoteIdException $invalidRemoteIdException) {
            $this->logger->notice('[NGRM][Cloudinary] ' . $invalidRemoteIdException->getMessage());

            throw new RemoteResourceNotFoundException($remoteId);
        }

        $this->triggerLegacyRemoteIdDeprecation($remoteId, $resource->getRemoteId());

        return $resource->setLegacyRemoteId($remoteId);
    }

    #[\Override]
    public function moveOnRemote(RemoteResource $resource, ?Folder $destinationFolder): RemoteResource
    {
        $cloudinaryRemoteId = $this->resolveForWrite($resource);

        if ($this->folderMode === self::FOLDER_MODE_FIXED) {
            $newCloudinaryRemoteId = (clone $cloudinaryRemoteId)->move($destinationFolder);

            $this->gateway->rename($cloudinaryRemoteId, $newCloudinaryRemoteId);

            return $resource->refresh(
                $this->loadFromRemoteByRemoteId($newCloudinaryRemoteId),
            );
        }

        $options = [
            'asset_folder' => $destinationFolder instanceof Folder ? $destinationFolder->getPath() : '/',
        ];

        $this->gateway->update($cloudinaryRemoteId, $options);

        return $resource->refresh(
            $this->loadFromRemoteByRemoteId($cloudinaryRemoteId),
        );
    }

    #[\Override]
    public function deleteFromRemote(RemoteResource $resource): void
    {
        $this->gateway->delete($this->getCloudinaryRemoteId($resource));
    }

    #[\Override]
    public function search(Query $query): Result
    {
        return $this->gateway->search($query);
    }

    #[\Override]
    public function searchCount(Query $query): int
    {
        return $this->gateway->searchCount($query);
    }

    #[\Override]
    public function updateOnRemote(RemoteResource $resource): void
    {
        $cloudinaryRemoteId = $this->resolveForWrite($resource);

        $options = [
            'context' => array_merge(
                $resource->getContext(),
                [
                    'alt' => $resource->getAltText() ?? '',
                    'caption' => $resource->getCaption() ?? '',
                    'original_filename' => (string) $resource->getOriginalFilename(),
                ],
            ),
            'tags' => $resource->getTags(),
        ];

        // The Upload API replaces the tags with the given ones, but ignores an empty list.
        if (count($resource->getTags()) === 0) {
            $this->gateway->removeAllTagsFromResource($cloudinaryRemoteId);
        }

        $this->gateway->update($cloudinaryRemoteId, $options);
    }

    #[\Override]
    public function generateDownloadLink(RemoteResource $resource, array $transformations = []): string
    {
        $options = [];
        if (count($transformations) > 0) {
            $options['transformation'] = $transformations;
        }

        return $this->gateway->getDownloadLink(
            $this->getCloudinaryRemoteId($resource),
            $options,
            $resource instanceof AuthenticatedRemoteResource ? $resource->getToken() : null,
        );
    }

    #[\Override]
    public function authenticateRemoteResource(RemoteResource $resource, AuthToken $token): AuthenticatedRemoteResource
    {
        $url = $this->gateway->getAuthenticatedUrl($this->getCloudinaryRemoteId($resource), $token);

        return new AuthenticatedRemoteResource($resource, $url, $token);
    }

    #[\Override]
    public function authenticateRemoteResourceLocation(RemoteResourceLocation $location, AuthToken $token): RemoteResourceLocation
    {
        $url = $this->gateway->getAuthenticatedUrl(
            $this->getCloudinaryRemoteId($location->getRemoteResource()),
            $token,
        );

        return new RemoteResourceLocation(
            remoteResource: new AuthenticatedRemoteResource(
                remoteResource: $location->getRemoteResource(),
                url: $url,
                token: $token,
            ),
            source: $location->getSource(),
            cropSettings: $location->getCropSettings(),
            watermarkText: $location->getWatermarkText(),
            id: $location->getId(),
            altTextOverride: $location->getAltTextOverride(),
            captionOverride: $location->getCaptionOverride(),
            position: $location->getPosition(),
        );
    }

    #[\Override]
    protected function isLegacyRemoteId(string $remoteId): bool
    {
        return CloudinaryRemoteId::isLegacyRemoteId($remoteId);
    }

    /**
     * Until the remote ID of a resource stored before 4.0 is switched to the asset ID
     * (by the backfill command or a webhook notification), it's the legacy remote ID.
     */
    #[\Override]
    protected function findStoredResourceWithOldRemoteId(RemoteResource $resource): ?RemoteResource
    {
        if (CloudinaryRemoteId::isLegacyRemoteId($resource->getRemoteId()) || $resource->getProviderDataProperty('public_id') === null) {
            return null;
        }

        $remoteResource = $this->resourceRepository->findOneBy([
            'remoteId' => $this->getCloudinaryRemoteId($resource)->getLegacyRemoteId(),
        ]);

        return $remoteResource instanceof RemoteResource ? $remoteResource : null;
    }

    #[\Override]
    protected function internalListFolders(?Folder $parent = null): array
    {
        return array_map(
            Folder::fromPath(...),
            $parent instanceof Folder
                ? $this->gateway->listSubFolders($parent->getPath())
                : $this->gateway->listFolders(),
        );
    }

    #[\Override]
    protected function internalCreateFolder(string $name, ?Folder $parent = null): Folder
    {
        $path = $name;
        if ($parent instanceof Folder) {
            $path = $parent->getPath() . '/' . $path;
        }

        $this->gateway->createFolder($path);

        return Folder::fromPath($path);
    }

    #[\Override]
    protected function internalCountInFolder(Folder $folder): int
    {
        return $this->gateway->countResourcesInFolder($folder->getPath());
    }

    #[\Override]
    protected function internalListTags(): array
    {
        return $this->gateway->listTags();
    }

    #[\Override]
    protected function internalUpload(ResourceStruct $resourceStruct): RemoteResource
    {
        return $this->gateway->upload(
            $resourceStruct->getFileStruct()->getUri(),
            $this->uploadOptionsResolver->resolve($resourceStruct),
        );
    }

    #[\Override]
    protected function internalBuildVariation(RemoteResource $resource, array $transformations = []): RemoteResourceVariation
    {
        $variationUrl = $this->gateway->getVariationUrl(
            $this->getCloudinaryRemoteId($resource),
            $transformations,
            $resource instanceof AuthenticatedRemoteResource ? $resource->getToken() : null,
        );

        return new RemoteResourceVariation($resource, $variationUrl, $transformations);
    }

    #[\Override]
    protected function internalBuildVideoThumbnail(RemoteResource $resource, array $transformations = [], ?int $startOffset = null): RemoteResourceVariation
    {
        $options = [
            'resource_type' => 'video',
            'transformation' => $transformations,
        ];

        if ($resource->getType() === RemoteResource::TYPE_AUDIO) {
            $options['raw_transformation'] = 'fl_waveform';
        }

        $options['start_offset'] = $startOffset ?? 'auto';

        $thumbnailUrl = $this->gateway->getVideoThumbnail(
            $this->getCloudinaryRemoteId($resource),
            $options,
            $resource instanceof AuthenticatedRemoteResource ? $resource->getToken() : null,
        );

        $defaultPosterOptions = [
            'format' => TagConfig::VIDEO_POSTER_FORMAT,
            'resource_type' => 'video',
        ];

        return new RemoteResourceVariation($resource, $thumbnailUrl, array_merge($defaultPosterOptions, $options));
    }

    #[\Override]
    protected function generatePictureTag(RemoteResource $resource, array $transformations = [], array $htmlAttributes = []): string
    {
        if (!($htmlAttributes['alt'] ?? null) && $resource->getAltText()) {
            $htmlAttributes['alt'] = $resource->getAltText();
        }

        if (!($htmlAttributes['title'] ?? null) && $resource->getCaption()) {
            $htmlAttributes['title'] = $resource->getCaption();
        }

        $options = [
            'secure' => true,
            'attributes' => $htmlAttributes,
        ];

        if (count($transformations) > 0) {
            $options['transformation'] = $transformations;
        }

        return $this->gateway->getImageTag(
            $this->getCloudinaryRemoteId($resource),
            $options,
            $resource instanceof AuthenticatedRemoteResource ? $resource->getToken() : null,
        );
    }

    #[\Override]
    protected function generateVideoTag(RemoteResource $resource, array $transformations = [], array $htmlAttributes = []): string
    {
        $options = [
            'secure' => true,
            'fallback_content' => 'Your browser does not support HTML5 video tags',
            'controls' => true,
            'poster' => [
                'secure' => true,
            ],
            'attributes' => $htmlAttributes,
        ];

        if (count($transformations) > 0) {
            $options['transformation'] = $transformations;
            $options['poster']['transformation'] = $transformations;
        }

        if ($resource->getType() === RemoteResource::TYPE_AUDIO) {
            $options['poster']['raw_transformation'] = 'fl_waveform';
        }

        return $this->gateway->getVideoTag(
            $this->getCloudinaryRemoteId($resource),
            $options,
            $resource instanceof AuthenticatedRemoteResource ? $resource->getToken() : null,
        );
    }

    #[\Override]
    protected function generateVideoThumbnailTag(RemoteResource $resource, array $transformations = [], array $htmlAttributes = []): string
    {
        $thumbnailUrl = $this->buildVideoThumbnailRawVariation($resource, $transformations)->getUrl();

        if (!($htmlAttributes['alt'] ?? null) && $resource->getAltText()) {
            $htmlAttributes['alt'] = $resource->getAltText();
        }

        if (!($htmlAttributes['title'] ?? null) && $resource->getCaption()) {
            $htmlAttributes['title'] = $resource->getCaption();
        }

        $options = [
            'secure' => true,
            'attributes' => $htmlAttributes,
        ];

        if (count($transformations) > 0) {
            $options['transformation'] = $transformations;
        }

        $thumbnailTag = $this->gateway->getImageTag(
            $this->getCloudinaryRemoteId($resource),
            $options,
            $resource instanceof AuthenticatedRemoteResource ? $resource->getToken() : null,
        );

        preg_match('/src=["|\']([^"|\']*)["|\']/', $thumbnailTag, $parts);

        if (count($parts) > 1) {
            return str_replace($parts[1], $thumbnailUrl, $thumbnailTag);
        }

        return $thumbnailTag;
    }

    #[\Override]
    protected function generateAudioTag(RemoteResource $resource, array $transformations = [], array $htmlAttributes = []): string
    {
        $options = [
            'secure' => true,
            'fallback_content' => 'Your browser does not support HTML5 audio tags',
            'controls' => true,
            'attributes' => $htmlAttributes,
        ];

        $tag = $this->gateway->getVideoTag(
            $this->getCloudinaryRemoteId($resource),
            $options,
            $resource instanceof AuthenticatedRemoteResource ? $resource->getToken() : null,
        );

        return str_replace(
            ['<video', '</video>'],
            ['<audio', '</audio>'],
            $tag,
        );
    }

    #[\Override]
    protected function generateDocumentTag(RemoteResource $resource, array $transformations = [], array $htmlAttributes = []): string
    {
        return $this->generateDownloadTag($resource, $transformations, $htmlAttributes);
    }

    #[\Override]
    protected function generateDownloadTag(RemoteResource $resource, array $transformations = [], array $htmlAttributes = []): string
    {
        $downloadLink = $this->generateDownloadLink($resource, $transformations);
        $filename = basename($downloadLink);

        unset($htmlAttributes['href']);

        $htmlAttributesString = '';
        foreach ($htmlAttributes as $attributeKey => $attributeValue) {
            $htmlAttributesString .= sprintf(' %s="%s"', $attributeKey, $attributeValue);
        }

        return sprintf('<a href="%s"%s>%s</a>', $downloadLink, $htmlAttributesString, $filename);
    }

    /**
     * Checks that the stored public ID still belongs to the resource before writing by it. If the resource was
     * renamed meanwhile (a webhook notification was missed), the provider data and the URL of the resource are
     * updated. In fixed folder mode the public ID holds the folder and the name, so they're updated too.
     *
     * @throws RemoteResourceNotFoundException
     */
    private function resolveForWrite(RemoteResource $resource): CloudinaryRemoteId
    {
        $cloudinaryRemoteId = $this->gateway->resolve($this->getCloudinaryRemoteId($resource));

        if ($cloudinaryRemoteId->getProviderData() !== $resource->getProviderData()) {
            $resource
                ->setProviderData($cloudinaryRemoteId->getProviderData())
                ->setUrl($this->gateway->getDownloadLink($cloudinaryRemoteId));

            if ($this->folderMode === self::FOLDER_MODE_FIXED) {
                $resource
                    ->setFolder($cloudinaryRemoteId->getFolder())
                    ->setName(pathinfo($cloudinaryRemoteId->getResourceId(), PATHINFO_FILENAME));
            }
        }

        return $cloudinaryRemoteId;
    }

    /**
     * @throws RemoteResourceNotFoundException
     */
    private function loadFromRemoteByRemoteId(CloudinaryRemoteId $cloudinaryRemoteId): RemoteResource
    {
        return $cloudinaryRemoteId->getAssetId() !== null
            ? $this->gateway->getByAssetId($cloudinaryRemoteId->getAssetId())
            : $this->gateway->get($cloudinaryRemoteId);
    }

    private function getCloudinaryRemoteId(RemoteResource $resource): CloudinaryRemoteId
    {
        return CloudinaryRemoteId::fromResource($resource, $this->folderMode);
    }
}
