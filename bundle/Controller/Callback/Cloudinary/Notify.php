<?php

declare(strict_types=1);

namespace Netgen\Bundle\RemoteMediaBundle\Controller\Callback\Cloudinary;

use Doctrine\Common\Collections\Criteria;
use Doctrine\ORM\EntityManagerInterface;
use Netgen\RemoteMedia\API\ProviderInterface;
use Netgen\RemoteMedia\API\Values\Folder;
use Netgen\RemoteMedia\API\Values\RemoteResource;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\CacheableGatewayInterface;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\CloudinaryProvider;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\CloudinaryRemoteId;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\GatewayInterface;
use Netgen\RemoteMedia\Core\RequestVerifierInterface;
use Netgen\RemoteMedia\Event\Cloudinary\NotificationReceivedEvent;
use Netgen\RemoteMedia\Exception\RemoteResourceNotFoundException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function basename;
use function is_array;
use function json_decode;
use function pathinfo;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;

use const PATHINFO_FILENAME;

/**
 * Handles the webhook notifications of Cloudinary.
 *
 * Every notification about assets carries their asset ID, which is the remote ID of the stored resource,
 * so no API calls are needed. Resources stored before 4.0, whose remote ID is not switched to the asset ID yet,
 * are found by their legacy remote ID and switched to the asset ID.
 *
 * @see https://cloudinary.com/documentation/notifications
 */
final class Notify extends AbstractController
{
    private const string RESOURCE_UPLOAD = 'upload';

    private const string RESOURCE_DELETE = 'delete';

    private const string RESOURCE_MOVE = 'move';

    private const string RESOURCE_TAGS_CHANGED = 'resource_tags_changed';

    private const string RESOURCE_CONTEXT_CHANGED = 'resource_context_changed';

    private const string RESOURCE_RENAME = 'rename';

    private const string RESOURCE_DISPLAY_NAME_CHANGED = 'resource_display_name_changed';

    private const string FOLDER_CREATE = 'create_folder';

    private const string FOLDER_DELETE = 'delete_folder';

    private const string FOLDER_MOVE_RENAME = 'move_or_rename_asset_folder';

    public function __construct(
        private readonly GatewayInterface $gateway,
        private readonly ProviderInterface $provider,
        private readonly RequestVerifierInterface $signatureVerifier,
        private readonly EntityManagerInterface $entityManager,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly string $folderMode,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        if (!$this->signatureVerifier->verify($request)) {
            return $this->returnUnverified();
        }

        $event = new NotificationReceivedEvent($request);
        $this->eventDispatcher->dispatch($event, NotificationReceivedEvent::NAME);

        $requestContent = json_decode($request->getContent(), true);
        $requestContent = is_array($requestContent) ? $requestContent : [];
        $notificationType = $requestContent['notification_type'] ?? null;

        switch ($notificationType) {
            case self::RESOURCE_UPLOAD:
                $this->handleResourceUploaded($requestContent);

                break;

            case self::RESOURCE_DELETE:
                $this->handleResourceDeleted($requestContent);

                break;

            case self::RESOURCE_MOVE:
                $this->handleResourceMoved($requestContent);

                break;

            case self::RESOURCE_TAGS_CHANGED:
                $this->handleTagsChanged($requestContent);

                break;

            case self::RESOURCE_CONTEXT_CHANGED:
                $this->handleContextChanged($requestContent);

                break;

            case self::RESOURCE_RENAME:
                $this->handleResourceRenamed($requestContent);

                break;

            case self::RESOURCE_DISPLAY_NAME_CHANGED:
                $this->handleDisplayNameChanged($requestContent);

                break;

            case self::FOLDER_CREATE:
            case self::FOLDER_DELETE:
                $this->handleFoldersChanged();

                break;

            case self::FOLDER_MOVE_RENAME:
                $this->handleFolderMovedOrRenamed($requestContent);

                break;
        }

        return $this->returnSuccess();
    }

    private function returnUnverified(): JsonResponse
    {
        return new JsonResponse('Signature did not pass data verification!', Response::HTTP_BAD_REQUEST);
    }

    private function returnSuccess(): JsonResponse
    {
        return new JsonResponse('Notification handled.');
    }

    /**
     * A new upload isn't stored yet, an overwrite of a stored resource updates it.
     */
    private function handleResourceUploaded(array $requestContent): void
    {
        $cloudinaryRemoteId = $this->createRemoteId($requestContent, (string) $requestContent['public_id']);

        if ($this->gateway instanceof CacheableGatewayInterface) {
            $this->gateway->invalidateResourceListCache();
            $this->gateway->invalidateTagsCache();
            $this->gateway->invalidateFoldersCache();
        }

        $this->invalidateResourceCache($cloudinaryRemoteId);

        $resource = $this->findResource($cloudinaryRemoteId);

        if (!$resource instanceof RemoteResource) {
            return;
        }

        $resource
            ->setProviderData($cloudinaryRemoteId->getProviderData())
            ->setUrl($this->gateway->getDownloadLink($cloudinaryRemoteId))
            ->setName($this->resolveName($cloudinaryRemoteId, $requestContent['display_name'] ?? null, $resource))
            ->setVersion((string) $requestContent['version'])
            ->setSize($requestContent['bytes'])
            ->setTags($requestContent['tags'] ?? []);

        if (($requestContent['etag'] ?? null) !== null) {
            $resource->setMd5($requestContent['etag']);
        }

        $this->provider->store($resource);
    }

    private function handleResourceDeleted(array $requestContent): void
    {
        if ($this->gateway instanceof CacheableGatewayInterface) {
            $this->gateway->invalidateResourceListCache();
            $this->gateway->invalidateTagsCache();
            $this->gateway->invalidateFoldersCache();
        }

        foreach ($requestContent['resources'] ?? [] as $key => $resourceData) {
            $cloudinaryRemoteId = $this->createRemoteId($resourceData, (string) ($resourceData['public_id'] ?? $key));

            $this->invalidateResourceCache($cloudinaryRemoteId);

            $resource = $this->findResource($cloudinaryRemoteId);

            if ($resource instanceof RemoteResource) {
                $this->provider->remove($resource);
            }
        }
    }

    /**
     * Assets are moved between asset folders in dynamic folder mode only. In fixed folder mode
     * a move changes the public ID and Cloudinary sends a rename notification.
     */
    private function handleResourceMoved(array $requestContent): void
    {
        if ($this->folderMode !== CloudinaryProvider::FOLDER_MODE_DYNAMIC) {
            return;
        }

        if ($this->gateway instanceof CacheableGatewayInterface) {
            $this->gateway->invalidateResourceListCache();
            $this->gateway->invalidateFoldersCache();
        }

        foreach ($requestContent['resources'] ?? [] as $key => $resourceData) {
            $cloudinaryRemoteId = $this->createRemoteId($resourceData, (string) ($resourceData['public_id'] ?? $key));

            $this->invalidateResourceCache($cloudinaryRemoteId);

            $resource = $this->findResource($cloudinaryRemoteId);

            if (!$resource instanceof RemoteResource) {
                continue;
            }

            $folderPath = (string) ($resourceData['to_asset_folder'] ?? '');
            $resource->setFolder($folderPath !== '' ? Folder::fromPath($folderPath) : null);

            if (($resourceData['display_name'] ?? null) !== null) {
                $resource->setName($resourceData['display_name']);
            }

            $this->provider->store($resource);
        }
    }

    /**
     * The asset ID stays the same, only the public ID in the provider data changes. In fixed folder mode
     * the public ID holds the folder and the name, so they change too.
     */
    private function handleResourceRenamed(array $requestContent): void
    {
        if ($this->gateway instanceof CacheableGatewayInterface) {
            $this->gateway->invalidateResourceListCache();
            $this->gateway->invalidateFoldersCache();
        }

        $fromRemoteId = $this->createRemoteId($requestContent, (string) $requestContent['from_public_id']);
        $toRemoteId = $this->createRemoteId($requestContent, (string) $requestContent['to_public_id']);

        $this->invalidateResourceCache($fromRemoteId);
        $this->invalidateResourceCache($toRemoteId);

        $resource = $this->findResource($fromRemoteId);

        if (!$resource instanceof RemoteResource) {
            return;
        }

        $resource
            ->setProviderData($toRemoteId->getProviderData())
            ->setUrl($this->gateway->getDownloadLink($toRemoteId))
            ->setName($this->resolveName($toRemoteId, $requestContent['display_name'] ?? null, $resource));

        if ($this->folderMode === CloudinaryProvider::FOLDER_MODE_FIXED) {
            $resource->setFolder($toRemoteId->getFolder());
        }

        $this->provider->store($resource);
    }

    /**
     * Assets have display names in dynamic folder mode only.
     */
    private function handleDisplayNameChanged(array $requestContent): void
    {
        if ($this->folderMode !== CloudinaryProvider::FOLDER_MODE_DYNAMIC) {
            return;
        }

        if ($this->gateway instanceof CacheableGatewayInterface) {
            $this->gateway->invalidateResourceListCache();
        }

        foreach ($requestContent['resources'] ?? [] as $key => $resourceData) {
            $cloudinaryRemoteId = $this->createRemoteId($resourceData, (string) ($resourceData['public_id'] ?? $key));

            $this->invalidateResourceCache($cloudinaryRemoteId);

            $resource = $this->findResource($cloudinaryRemoteId);

            if (!$resource instanceof RemoteResource) {
                continue;
            }

            $resource->setName($resourceData['new_display_name']);

            $this->provider->store($resource);
        }
    }

    private function handleTagsChanged(array $requestContent): void
    {
        if ($this->gateway instanceof CacheableGatewayInterface) {
            $this->gateway->invalidateTagsCache();
        }

        foreach ($requestContent['resources'] ?? [] as $key => $resourceData) {
            $cloudinaryRemoteId = $this->createRemoteId($resourceData, (string) ($resourceData['public_id'] ?? $key));

            $this->invalidateResourceCache($cloudinaryRemoteId);

            $resource = $this->findResource($cloudinaryRemoteId);

            if (!$resource instanceof RemoteResource) {
                continue;
            }

            foreach ($resourceData['added'] ?? [] as $tag) {
                $resource->addTag($tag);
            }

            foreach ($resourceData['removed'] ?? [] as $tag) {
                $resource->removeTag($tag);
            }

            foreach ($resourceData['updated'] ?? [] as $tag) {
                $resource->addTag($tag);
            }

            $this->provider->store($resource);
        }
    }

    /**
     * The resources are keyed by the public ID.
     */
    private function handleContextChanged(array $requestContent): void
    {
        foreach ($requestContent['resources'] ?? [] as $key => $resourceData) {
            $publicId = (string) ($resourceData['public_id'] ?? $key);
            $cloudinaryRemoteId = $this->createRemoteId($resourceData, $publicId);

            $this->invalidateResourceCache($cloudinaryRemoteId);

            $resource = $this->findResource($cloudinaryRemoteId);

            if (!$resource instanceof RemoteResource) {
                continue;
            }

            $filenameFromPublicId = basename($publicId);

            foreach (['added', 'updated'] as $change) {
                foreach ($resourceData[$change] ?? [] as $value) {
                    match ($value['name']) {
                        'alt' => $resource->setAltText($value['value']),
                        'caption' => $resource->setCaption($value['value']),
                        'original_filename' => $resource->setOriginalFilename($value['value'] ?? $filenameFromPublicId),
                        default => $resource->addContextProperty($value['name'], $value['value']),
                    };
                }
            }

            foreach ($resourceData['removed'] ?? [] as $value) {
                match ($value['name']) {
                    'alt' => $resource->setAltText(null),
                    'caption' => $resource->setCaption(null),
                    'original_filename' => $resource->setOriginalFilename($filenameFromPublicId),
                    default => $resource->removeContextProperty($value['name']),
                };
            }

            $this->provider->store($resource);
        }
    }

    private function handleFoldersChanged(): void
    {
        if ($this->gateway instanceof CacheableGatewayInterface) {
            $this->gateway->invalidateFoldersCache();
        }
    }

    /**
     * Asset folders are moved and renamed in dynamic folder mode only. The notification has the old and the new
     * path of the folder only, the resources in it and in its subfolders get the new path.
     */
    private function handleFolderMovedOrRenamed(array $requestContent): void
    {
        $this->handleFoldersChanged();

        $fromPath = trim((string) ($requestContent['from_path'] ?? ''), '/');
        $toPath = trim((string) ($requestContent['to_path'] ?? ''), '/');

        if ($this->folderMode !== CloudinaryProvider::FOLDER_MODE_DYNAMIC || $fromPath === '' || $toPath === '' || $fromPath === $toPath) {
            return;
        }

        if ($this->gateway instanceof CacheableGatewayInterface) {
            $this->gateway->invalidateResourceListCache();
        }

        // The repository runs it as LIKE, which treats "_" and "%" in the path as wildcards, so the matches are checked once more.
        $resources = $this->entityManager
            ->getRepository(RemoteResource::class)
            ->matching(
                Criteria::create()->where(
                    Criteria::expr()->orX(
                        Criteria::expr()->eq('folder', $fromPath),
                        Criteria::expr()->startsWith('folder', $fromPath . '/'),
                    ),
                ),
            );

        foreach ($resources as $resource) {
            $folderPath = $resource->getFolder()?->getPath();

            if ($folderPath !== $fromPath && !str_starts_with((string) $folderPath, $fromPath . '/')) {
                continue;
            }

            $resource->setFolder(Folder::fromPath($toPath . substr((string) $folderPath, strlen($fromPath))));

            $this->invalidateResourceCache(CloudinaryRemoteId::fromResource($resource, $this->folderMode));

            $this->provider->store($resource);
        }
    }

    private function createRemoteId(array $data, string $publicId): CloudinaryRemoteId
    {
        return new CloudinaryRemoteId(
            $data['type'] ?? 'upload',
            $data['resource_type'] ?? 'image',
            $publicId,
            $this->folderMode,
            ($data['asset_id'] ?? null) !== null ? (string) $data['asset_id'] : null,
        );
    }

    /**
     * Finds the stored resource by the asset ID. A resource stored before 4.0, whose remote ID
     * is still the legacy remote ID, is switched to the asset ID here.
     */
    private function findResource(CloudinaryRemoteId $cloudinaryRemoteId): ?RemoteResource
    {
        $assetId = $cloudinaryRemoteId->getAssetId();

        if ($assetId !== null) {
            try {
                return $this->provider->loadByRemoteId($assetId);
            } catch (RemoteResourceNotFoundException) {
            }
        }

        // The legacy remote ID column isn't used: it keeps the remote ID a resource had in 3.x,
        // which may belong to another resource on Cloudinary by now.
        $resource = $this->entityManager
            ->getRepository(RemoteResource::class)
            ->findOneBy(['remoteId' => $cloudinaryRemoteId->getLegacyRemoteId()]);

        if (!$resource instanceof RemoteResource) {
            return null;
        }

        // A resource stored by 3.x after the migration (eg. during a rolling deploy) has neither the legacy
        // remote ID nor the provider data. Its remote ID is the legacy remote ID, which matches the notification.
        if ($resource->getProviderData() === []) {
            $resource->setProviderData($cloudinaryRemoteId->getProviderData());
        }

        if ($assetId !== null) {
            if ($resource->getLegacyRemoteId() === null && !$this->isLegacyRemoteIdTaken($resource->getRemoteId())) {
                $resource->setLegacyRemoteId($resource->getRemoteId());
            }

            $resource->setRemoteId($assetId);
        }

        return $resource;
    }

    /**
     * The legacy remote ID is unique. Another resource has it if it had the public ID before it was renamed.
     */
    private function isLegacyRemoteIdTaken(string $legacyRemoteId): bool
    {
        return $this->entityManager
            ->getRepository(RemoteResource::class)
            ->findOneBy(['legacyRemoteId' => $legacyRemoteId]) instanceof RemoteResource;
    }

    private function invalidateResourceCache(CloudinaryRemoteId $cloudinaryRemoteId): void
    {
        if ($this->gateway instanceof CacheableGatewayInterface) {
            $this->gateway->invalidateResourceCache($cloudinaryRemoteId);
        }
    }

    /**
     * In fixed folder mode the name is the file name of the public ID. In dynamic folder mode it's
     * the display name, which a rename doesn't change.
     */
    private function resolveName(CloudinaryRemoteId $cloudinaryRemoteId, ?string $displayName, RemoteResource $resource): string
    {
        $nameFromPublicId = pathinfo($cloudinaryRemoteId->getResourceId(), PATHINFO_FILENAME);

        if ($this->folderMode === CloudinaryProvider::FOLDER_MODE_FIXED) {
            return $nameFromPublicId;
        }

        return $displayName ?? $resource->getName() ?? $nameFromPublicId;
    }
}
