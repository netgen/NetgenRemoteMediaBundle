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
use function preg_match;
use function sprintf;
use function str_replace;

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
     * @throws RemoteResourceNotFoundException
     */
    #[\Override]
    public function loadFromRemote(string $remoteId): RemoteResource
    {
        try {
            return $this->gateway->get(
                CloudinaryRemoteId::fromRemoteId($remoteId, $this->folderMode),
            );
        } catch (InvalidRemoteIdException $invalidRemoteIdException) {
            $this->logger->notice('[NGRM][Cloudinary] ' . $invalidRemoteIdException->getMessage());
        }

        throw new RemoteResourceNotFoundException($remoteId);
    }

    #[\Override]
    public function moveOnRemote(RemoteResource $resource, ?Folder $destinationFolder): RemoteResource
    {
        if ($this->folderMode === self::FOLDER_MODE_FIXED) {
            $cloudinaryRemoteId = CloudinaryRemoteId::fromRemoteId($resource->getRemoteId(), $this->folderMode);
            $newCloudinaryRemoteId = (clone $cloudinaryRemoteId)->move($destinationFolder);

            $this->gateway->rename($cloudinaryRemoteId, $newCloudinaryRemoteId);

            return $resource->refresh(
                $this->loadFromRemote($newCloudinaryRemoteId->getRemoteId()),
            );
        }

        $options = [
            'asset_folder' => $destinationFolder instanceof Folder ? $destinationFolder->getPath() : '/',
        ];

        $this->gateway->update(
            CloudinaryRemoteId::fromRemoteId($resource->getRemoteId(), $this->folderMode),
            $options,
        );

        return $resource->refresh(
            $this->loadFromRemote($resource->getRemoteId()),
        );
    }

    #[\Override]
    public function deleteFromRemote(RemoteResource $resource): void
    {
        $this->gateway->delete(
            CloudinaryRemoteId::fromRemoteId($resource->getRemoteId(), $this->folderMode),
        );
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

        if (count($resource->getTags()) === 0) {
            $this->gateway->removeAllTagsFromResource(
                CloudinaryRemoteId::fromRemoteId($resource->getRemoteId(), $this->folderMode),
            );
        }

        $this->gateway->update(
            CloudinaryRemoteId::fromRemoteId($resource->getRemoteId(), $this->folderMode),
            $options,
        );
    }

    #[\Override]
    public function generateDownloadLink(RemoteResource $resource, array $transformations = []): string
    {
        $options = [];
        if (count($transformations) > 0) {
            $options['transformation'] = $transformations;
        }

        return $this->gateway->getDownloadLink(
            CloudinaryRemoteId::fromRemoteId($resource->getRemoteId(), $this->folderMode),
            $options,
            $resource instanceof AuthenticatedRemoteResource ? $resource->getToken() : null,
        );
    }

    #[\Override]
    public function authenticateRemoteResource(RemoteResource $resource, AuthToken $token): AuthenticatedRemoteResource
    {
        $url = $this->gateway->getAuthenticatedUrl(CloudinaryRemoteId::fromRemoteId($resource->getRemoteId(), $this->folderMode), $token);

        return new AuthenticatedRemoteResource($resource, $url, $token);
    }

    #[\Override]
    public function authenticateRemoteResourceLocation(RemoteResourceLocation $location, AuthToken $token): RemoteResourceLocation
    {
        $url = $this->gateway->getAuthenticatedUrl(
            CloudinaryRemoteId::fromRemoteId($location->getRemoteResource()->getRemoteId(), $this->folderMode),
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
            CloudinaryRemoteId::fromRemoteId($resource->getRemoteId(), $this->folderMode),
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
            CloudinaryRemoteId::fromRemoteId($resource->getRemoteId(), $this->folderMode),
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
            CloudinaryRemoteId::fromRemoteId($resource->getRemoteId(), $this->folderMode),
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
            CloudinaryRemoteId::fromRemoteId($resource->getRemoteId(), $this->folderMode),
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
            CloudinaryRemoteId::fromRemoteId($resource->getRemoteId(), $this->folderMode),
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
            CloudinaryRemoteId::fromRemoteId($resource->getRemoteId(), $this->folderMode),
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
}
