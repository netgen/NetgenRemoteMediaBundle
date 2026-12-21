<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Core;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectRepository;
use Netgen\RemoteMedia\API\Factory\DateTime as DateTimeFactoryInterface;
use Netgen\RemoteMedia\API\ProviderInterface;
use Netgen\RemoteMedia\API\Upload\ResourceStruct;
use Netgen\RemoteMedia\API\Values\Folder;
use Netgen\RemoteMedia\API\Values\RemoteResource;
use Netgen\RemoteMedia\API\Values\RemoteResourceLocation;
use Netgen\RemoteMedia\API\Values\RemoteResourceVariation;
use Netgen\RemoteMedia\Core\Resolver\Variation as VariationResolver;
use Netgen\RemoteMedia\Core\Transformation\Registry as TransformationRegistry;
use Netgen\RemoteMedia\Exception\NamedRemoteResourceLocationNotFoundException;
use Netgen\RemoteMedia\Exception\NamedRemoteResourceNotFoundException;
use Netgen\RemoteMedia\Exception\NotSupportedException;
use Netgen\RemoteMedia\Exception\RemoteResourceLocationNotFoundException;
use Netgen\RemoteMedia\Exception\RemoteResourceNotFoundException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function in_array;
use function sprintf;
use function trigger_deprecation;

abstract class AbstractProvider implements ProviderInterface
{
    protected ObjectRepository $resourceRepository;

    protected ObjectRepository $locationRepository;

    public function __construct(
        protected TransformationRegistry $registry,
        protected VariationResolver $variationResolver,
        protected EntityManagerInterface $entityManager,
        protected DateTimeFactoryInterface $dateTimeFactory,
        private array $namedRemoteResources,
        private array $namedRemoteResourceLocations,
        protected ?LoggerInterface $logger = null,
        private readonly bool $shouldDeleteFromRemote = false
    ) {
        $this->logger ??= new NullLogger();

        $this->resourceRepository = $entityManager->getRepository(RemoteResource::class);
        $this->locationRepository = $entityManager->getRepository(RemoteResourceLocation::class);
    }

    /**
     * @return Folder[]
     *
     * @throws NotSupportedException
     */
    #[\Override]
    public function listFolders(?Folder $parent = null): array
    {
        if (!$this->supportsFolders()) {
            throw new NotSupportedException($this->getIdentifier(), 'folders');
        }

        return $this->internalListFolders($parent);
    }

    /**
     * @throws NotSupportedException
     */
    #[\Override]
    public function createFolder(string $name, ?Folder $parent = null): Folder
    {
        if (!$this->supportsFolders()) {
            throw new NotSupportedException($this->getIdentifier(), 'folders');
        }

        return $this->internalCreateFolder($name, $parent);
    }

    /**
     * @throws NotSupportedException
     */
    #[\Override]
    public function countInFolder(Folder $folder): int
    {
        if (!$this->supportsFolders()) {
            throw new NotSupportedException($this->getIdentifier(), 'folders');
        }

        return $this->internalCountInFolder($folder);
    }

    /**
     * @return string[]
     *
     * @throws NotSupportedException
     */
    #[\Override]
    public function listTags(): array
    {
        if (!$this->supportsTags()) {
            throw new NotSupportedException($this->getIdentifier(), 'tags');
        }

        return $this->internalListTags();
    }

    /**
     * @throws RemoteResourceNotFoundException
     */
    #[\Override]
    public function load(int $id): RemoteResource
    {
        $remoteResource = $this->resourceRepository->find($id);

        if ($remoteResource instanceof RemoteResource) {
            return $remoteResource;
        }

        throw new RemoteResourceNotFoundException((string) $id);
    }

    /**
     * @throws RemoteResourceNotFoundException
     */
    #[\Override]
    public function loadByRemoteId(string $remoteId): RemoteResource
    {
        if ($this->isLegacyRemoteId($remoteId)) {
            // A resource which is not switched to the new remote ID yet (eg. stored by 3.x after the migration,
            // or not found on the remote by the backfill) still has the legacy remote ID as its remote ID.
            $remoteResource = $this->resourceRepository->findOneBy(['legacyRemoteId' => $remoteId])
                ?? $this->resourceRepository->findOneBy(['remoteId' => $remoteId]);

            if ($remoteResource instanceof RemoteResource) {
                $this->triggerLegacyRemoteIdDeprecation($remoteId, $remoteResource->getRemoteId());

                return $remoteResource;
            }

            throw new RemoteResourceNotFoundException($remoteId);
        }

        $remoteResource = $this->resourceRepository->findOneBy(['remoteId' => $remoteId]);

        if ($remoteResource instanceof RemoteResource) {
            return $remoteResource;
        }

        throw new RemoteResourceNotFoundException($remoteId);
    }

    #[\Override]
    public function store(RemoteResource $resource): RemoteResource
    {
        if ($resource->getId()) {
            $resource->setUpdatedAt($this->dateTimeFactory->createCurrent());

            $this->entityManager->persist($resource);
            $this->entityManager->flush();

            return $resource;
        }

        $existingResource = $this->resourceRepository->findOneBy(['remoteId' => $resource->getRemoteId()])
            ?? $this->findStoredResourceWithOldRemoteId($resource);

        if (!$existingResource instanceof RemoteResource) {
            $this->releaseTakenLegacyRemoteId($resource);

            $this->entityManager->persist($resource);
            $this->entityManager->flush();

            return $resource;
        }

        $existingResource->refresh($resource);
        $existingResource->setUpdatedAt($this->dateTimeFactory->createCurrent());

        $this->releaseTakenLegacyRemoteId($existingResource);

        $this->entityManager->persist($existingResource);
        $this->entityManager->flush();

        return $existingResource;
    }

    #[\Override]
    public function move(RemoteResource $resource, ?Folder $destinationFolder): RemoteResource
    {
        $newResource = $this->moveOnRemote($resource, $destinationFolder);

        try {
            $existingResource = $resource->getId() !== null
                ? $this->load($resource->getId())
                : $this->loadByRemoteId($resource->getRemoteId());

            $existingResource->refresh($newResource);

            $this->store($existingResource);

            return $existingResource;
        } catch (RemoteResourceNotFoundException) {
        }

        return $newResource;
    }

    #[\Override]
    public function remove(RemoteResource $resource): void
    {
        $this->entityManager->remove($resource);
        $this->entityManager->flush();

        if ($this->shouldDeleteFromRemote && $this->supportsDelete()) {
            $this->deleteFromRemote($resource);
        }
    }

    /**
     * @throws RemoteResourceLocationNotFoundException
     */
    #[\Override]
    public function loadLocation(int $id): RemoteResourceLocation
    {
        $remoteResourceLocation = $this->locationRepository->find($id);

        if ($remoteResourceLocation instanceof RemoteResourceLocation) {
            return $remoteResourceLocation;
        }

        throw new RemoteResourceLocationNotFoundException($id);
    }

    #[\Override]
    public function storeLocation(RemoteResourceLocation $location): RemoteResourceLocation
    {
        $this->entityManager->persist($location);
        $this->entityManager->flush();

        return $location;
    }

    #[\Override]
    public function removeLocation(RemoteResourceLocation $resourceLocation): void
    {
        $this->entityManager->remove($resourceLocation);
        $this->entityManager->flush();
    }

    #[\Override]
    public function loadNamedRemoteResource(string $name): RemoteResource
    {
        if (($this->namedRemoteResources[$name] ?? null) === null) {
            throw new NamedRemoteResourceNotFoundException($name);
        }

        $remoteId = $this->namedRemoteResources[$name];

        try {
            return $this->loadByRemoteId($remoteId);
        } catch (RemoteResourceNotFoundException) {
            // The resource can be stored already, under a different remote ID, store() returns the stored one then.
            return $this->store($this->loadFromRemote($remoteId));
        }
    }

    #[\Override]
    public function loadNamedRemoteResourceLocation(string $name): RemoteResourceLocation
    {
        if (($this->namedRemoteResourceLocations[$name] ?? null) === null) {
            throw new NamedRemoteResourceLocationNotFoundException($name);
        }

        $source = $this->namedRemoteResourceLocations[$name]['source'] ?? 'named_remote_resource_location_' . $name;
        $watermarkText = $this->namedRemoteResourceLocations[$name]['watermark_text'] ?? null;
        $altTextOverride = $this->namedRemoteResourceLocations[$name]['alt_text'] ?? null;
        $captionOverride = $this->namedRemoteResourceLocations[$name]['caption'] ?? null;

        try {
            $location = $this->loadLocationBySource($source);

            $originalValues = [$location->getWatermarkText(), $location->getAltTextOverride(), $location->getCaptionOverride()];

            $location
                ->setWatermarkText($watermarkText)
                ->setAltTextOverride($altTextOverride)
                ->setCaptionOverride($captionOverride);

            if ($originalValues !== [$location->getWatermarkText(), $location->getAltTextOverride(), $location->getCaptionOverride()]) {
                $this->storeLocation($location);
            }

            return $location;
        } catch (RemoteResourceLocationNotFoundException) {
        }

        $remoteId = $this->namedRemoteResourceLocations[$name]['resource_remote_id'];

        try {
            $resource = $this->loadByRemoteId($remoteId);
        } catch (RemoteResourceNotFoundException) {
            $resource = $this->store($this->loadFromRemote($remoteId));
        }

        $location = new RemoteResourceLocation(
            remoteResource: $resource,
            source: $source,
            watermarkText: $watermarkText,
            altTextOverride: $altTextOverride,
            captionOverride: $captionOverride,
        );
        $this->storeLocation($location);

        return $location;
    }

    #[\Override]
    public function upload(ResourceStruct $resourceStruct): RemoteResource
    {
        $remoteResource = $this->internalUpload($resourceStruct);

        return $this->store($remoteResource);
    }

    #[\Override]
    public function buildVariation(RemoteResourceLocation $location, string $variationGroup, string $variationName): RemoteResourceVariation
    {
        $transformations = $this->variationResolver->processConfiguredVariation(
            $location,
            $this->getIdentifier(),
            $variationGroup,
            $variationName,
        );

        return $this->internalBuildVariation($location->getRemoteResource(), $transformations);
    }

    #[\Override]
    public function buildRawVariation(RemoteResource $resource, array $transformations): RemoteResourceVariation
    {
        return $this->internalBuildVariation($resource, $transformations);
    }

    #[\Override]
    public function buildVideoThumbnail(RemoteResource $resource, ?int $startOffset = null): RemoteResourceVariation
    {
        return $this->internalBuildVideoThumbnail($resource, [], $startOffset);
    }

    #[\Override]
    public function buildVideoThumbnailVariation(
        RemoteResourceLocation $location,
        string $variationGroup,
        string $variationName,
        ?int $startOffset = null
    ): RemoteResourceVariation {
        $transformations = $this->variationResolver->processConfiguredVariation(
            $location,
            $this->getIdentifier(),
            $variationGroup,
            $variationName,
        );

        return $this->internalBuildVideoThumbnail($location->getRemoteResource(), $transformations, $startOffset);
    }

    #[\Override]
    public function buildVideoThumbnailRawVariation(RemoteResource $resource, array $transformations = [], ?int $startOffset = null): RemoteResourceVariation
    {
        return $this->internalBuildVideoThumbnail($resource, $transformations, $startOffset);
    }

    #[\Override]
    public function generateHtmlTag(RemoteResource $resource, array $htmlAttributes = [], bool $forceVideo = false, bool $useThumbnail = false): string
    {
        return $this->generateRawVariationHtmlTag($resource, [], $htmlAttributes, $forceVideo, $useThumbnail);
    }

    #[\Override]
    public function generateLocationHtmlTag(RemoteResourceLocation $location, array $htmlAttributes = [], bool $forceVideo = false, bool $useThumbnail = false): string
    {
        return $this->generateRawVariationHtmlTag(
            $location->getRemoteResource(),
            [],
            $this->applyLocationOverrides($location, $htmlAttributes, $useThumbnail),
            $forceVideo,
            $useThumbnail,
        );
    }

    #[\Override]
    public function generateVariationHtmlTag(
        RemoteResourceLocation $location,
        string $variationGroup,
        string $variationName,
        array $htmlAttributes = [],
        bool $forceVideo = false,
        bool $useThumbnail = false
    ): string {
        $transformations = $this->variationResolver->processConfiguredVariation(
            $location,
            $this->getIdentifier(),
            $variationGroup,
            $variationName,
        );

        return $this->generateRawVariationHtmlTag(
            $location->getRemoteResource(),
            $transformations,
            $this->applyLocationOverrides($location, $htmlAttributes, $useThumbnail),
            $forceVideo,
            $useThumbnail,
        );
    }

    #[\Override]
    public function generateRawVariationHtmlTag(
        RemoteResource $resource,
        array $transformations = [],
        array $htmlAttributes = [],
        bool $forceVideo = false,
        bool $useThumbnail = false
    ): string {
        switch ($resource->getType()) {
            case RemoteResource::TYPE_IMAGE:
                return $this->generatePictureTag($resource, $transformations, $htmlAttributes);

            case RemoteResource::TYPE_VIDEO:
                return $useThumbnail
                    ? $this->generateVideoThumbnailTag($resource, $transformations, $htmlAttributes)
                    : $this->generateVideoTag($resource, $transformations, $htmlAttributes);

            case RemoteResource::TYPE_AUDIO:
                if ($useThumbnail) {
                    return $this->generateVideoThumbnailTag($resource, $transformations, $htmlAttributes);
                }

                return $forceVideo
                    ? $this->generateVideoTag($resource, $transformations, $htmlAttributes)
                    : $this->generateAudioTag($resource, $transformations, $htmlAttributes);

            case RemoteResource::TYPE_DOCUMENT:
                return $this->generateDocumentTag($resource, $transformations, $htmlAttributes);

            default:
                return $this->generateDownloadTag($resource, $transformations, $htmlAttributes);
        }
    }

    /**
     * Whether the remote ID has the format the provider used before its remote IDs became immutable.
     * A legacy remote ID is looked up in the legacy remote ID column.
     */
    protected function isLegacyRemoteId(string $remoteId): bool
    {
        return false;
    }

    /**
     * Finds the stored resource which still has the remote ID it had before the provider switched to immutable
     * remote IDs, so storing the resource switches the row to the new remote ID instead of adding another one.
     */
    protected function findStoredResourceWithOldRemoteId(RemoteResource $resource): ?RemoteResource
    {
        return null;
    }

    protected function triggerLegacyRemoteIdDeprecation(string $legacyRemoteId, string $remoteId): void
    {
        trigger_deprecation(
            'netgen/remote-media-bundle',
            '4.0',
            sprintf(
                'Loading the remote resource by the legacy remote ID "%s" is deprecated and won\'t be supported in 5.0. Use its remote ID "%s" instead.',
                $legacyRemoteId,
                $remoteId,
            ),
        );
    }

    /**
     * @return Folder[]
     */
    abstract protected function internalListFolders(?Folder $parent = null): array;

    abstract protected function internalCreateFolder(string $name, ?Folder $parent = null): Folder;

    abstract protected function internalCountInFolder(Folder $folder): int;

    /**
     * @return string[]
     */
    abstract protected function internalListTags(): array;

    abstract protected function internalUpload(ResourceStruct $resourceStruct): RemoteResource;

    abstract protected function internalBuildVariation(RemoteResource $resource, array $transformations = []): RemoteResourceVariation;

    abstract protected function internalBuildVideoThumbnail(RemoteResource $resource, array $transformations = [], ?int $startOffset = null): RemoteResourceVariation;

    abstract protected function generatePictureTag(RemoteResource $resource, array $transformations = [], array $htmlAttributes = []): string;

    abstract protected function generateVideoTag(RemoteResource $resource, array $transformations = [], array $htmlAttributes = []): string;

    abstract protected function generateVideoThumbnailTag(RemoteResource $resource, array $transformations = [], array $htmlAttributes = []): string;

    abstract protected function generateAudioTag(RemoteResource $resource, array $transformations = [], array $htmlAttributes = []): string;

    abstract protected function generateDocumentTag(RemoteResource $resource, array $transformations = [], array $htmlAttributes = []): string;

    abstract protected function generateDownloadTag(RemoteResource $resource, array $transformations = [], array $htmlAttributes = []): string;

    /**
     * A legacy remote ID points to one resource only. A resource can't take it if another stored resource has it already.
     */
    private function releaseTakenLegacyRemoteId(RemoteResource $resource): void
    {
        if ($resource->getLegacyRemoteId() === null) {
            return;
        }

        $owner = $this->resourceRepository->findOneBy(['legacyRemoteId' => $resource->getLegacyRemoteId()]);

        if ($owner instanceof RemoteResource && $owner !== $resource) {
            $resource->setLegacyRemoteId(null);
        }
    }

    /**
     * @throws RemoteResourceLocationNotFoundException
     */
    private function loadLocationBySource(string $source): RemoteResourceLocation
    {
        $remoteResourceLocation = $this->locationRepository->findOneBy(['source' => $source]);

        if ($remoteResourceLocation instanceof RemoteResourceLocation) {
            return $remoteResourceLocation;
        }

        throw new RemoteResourceLocationNotFoundException(0);
    }

    /**
     * Location overrides take precedence over alt text and caption of the remote resource, but not over explicitly
     * provided attributes. Only tags rendered as an image (images and thumbnails) get them, as in generatePictureTag()
     * and generateVideoThumbnailTag().
     */
    private function applyLocationOverrides(RemoteResourceLocation $location, array $htmlAttributes, bool $useThumbnail): array
    {
        $type = $location->getRemoteResource()->getType();
        $isRenderedAsImage = $type === RemoteResource::TYPE_IMAGE
            || ($useThumbnail && in_array($type, [RemoteResource::TYPE_VIDEO, RemoteResource::TYPE_AUDIO], true));

        if (!$isRenderedAsImage) {
            return $htmlAttributes;
        }

        if (!($htmlAttributes['alt'] ?? null) && $location->getAltTextOverride() !== null) {
            $htmlAttributes['alt'] = $location->getAltTextOverride();
        }

        if (!($htmlAttributes['title'] ?? null) && $location->getCaptionOverride() !== null) {
            $htmlAttributes['title'] = $location->getCaptionOverride();
        }

        return $htmlAttributes;
    }
}
