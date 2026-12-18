<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Core\Provider\Cloudinary\Gateway\Cache;

use Netgen\RemoteMedia\API\Search\Query;
use Netgen\RemoteMedia\API\Search\Result;
use Netgen\RemoteMedia\API\Values\AuthToken;
use Netgen\RemoteMedia\API\Values\RemoteResource;
use Netgen\RemoteMedia\API\Values\StatusData;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\CacheableGatewayInterface;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\CloudinaryRemoteId;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\GatewayInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;

use function array_merge;
use function array_search;
use function array_unique;
use function array_values;
use function array_walk;
use function implode;
use function str_replace;
use function trim;

final readonly class Psr6CachedGateway implements CacheableGatewayInterface
{
    public const string PROJECT_KEY = 'ngremotemedia';

    public const string PROVIDER_KEY = 'cloudinary';

    public const string SEARCH = 'search';

    public const string SEARCH_COUNT = 'search_count';

    public const string FOLDER_LIST = 'folder_list';

    public const string TAG_LIST = 'tag_list';

    public const string COUNT = 'resources_count';

    public const string FOLDER_COUNT = 'folder_count';

    public const string RESOURCE_ID = 'resource';

    public const string ASSET_ID = 'asset';

    public function __construct(
        private GatewayInterface $gateway,
        private CacheItemPoolInterface $cache,
        private string $folderMode,
        private int $ttl = 7200,
    ) {}

    #[\Override]
    public function usage(): StatusData
    {
        return $this->gateway->usage();
    }

    #[\Override]
    public function isEncryptionEnabled(): bool
    {
        return $this->gateway->isEncryptionEnabled();
    }

    #[\Override]
    public function countResources(): int
    {
        $cacheKey = $this->washKey(
            implode('-', [self::PROJECT_KEY, self::PROVIDER_KEY, self::COUNT]),
        );

        $cacheItem = $this->cache->getItem($cacheKey);

        if ($cacheItem->isHit()) {
            return $cacheItem->get();
        }

        $count = $this->gateway->countResources();
        $cacheItem->set($count);
        $cacheItem->expiresAfter($this->ttl);

        if ($this->isCacheTaggable()) {
            $cacheItem->tag($this->getCacheTags(self::COUNT));
        }

        $this->cache->save($cacheItem);

        return $count;
    }

    #[\Override]
    public function countResourcesInFolder(string $folder): int
    {
        $cacheKey = $this->washKey(
            implode('-', [self::PROJECT_KEY, self::PROVIDER_KEY, self::FOLDER_COUNT, $folder]),
        );

        $cacheItem = $this->cache->getItem($cacheKey);

        if ($cacheItem->isHit()) {
            return $cacheItem->get();
        }

        $count = $this->gateway->countResourcesInFolder($folder);
        $cacheItem->set($count);
        $cacheItem->expiresAfter($this->ttl);

        if ($this->isCacheTaggable()) {
            $cacheItem->tag($this->getCacheTags(self::FOLDER_COUNT));
        }

        $this->cache->save($cacheItem);

        return $count;
    }

    #[\Override]
    public function listFolders(): array
    {
        $cacheKey = $this->washKey(
            implode('-', [self::PROJECT_KEY, self::PROVIDER_KEY, self::FOLDER_LIST]),
        );

        $cacheItem = $this->cache->getItem($cacheKey);

        if ($cacheItem->isHit()) {
            return $cacheItem->get();
        }

        $list = $this->gateway->listFolders();
        $cacheItem->set($list);
        $cacheItem->expiresAfter($this->ttl);

        if ($this->isCacheTaggable()) {
            $cacheItem->tag($this->getCacheTags(self::FOLDER_LIST));
        }

        $this->cache->save($cacheItem);

        return $list;
    }

    #[\Override]
    public function listSubFolders(string $parentFolder): array
    {
        $cacheKey = $this->washKey(
            implode('-', [self::PROJECT_KEY, self::PROVIDER_KEY, self::FOLDER_LIST, $parentFolder]),
        );

        $cacheItem = $this->cache->getItem($cacheKey);

        if ($cacheItem->isHit()) {
            return $cacheItem->get();
        }

        $list = $this->gateway->listSubFolders($parentFolder);
        $cacheItem->set($list);
        $cacheItem->expiresAfter($this->ttl);

        if ($this->isCacheTaggable()) {
            $cacheItem->tag($this->getCacheTags(self::FOLDER_LIST));
        }

        $this->cache->save($cacheItem);

        return $list;
    }

    #[\Override]
    public function createFolder(string $path): void
    {
        $this->gateway->createFolder($path);
        $this->invalidateFoldersCache();
    }

    #[\Override]
    public function get(CloudinaryRemoteId $remoteId): RemoteResource
    {
        $cacheKey = $this->getResourceCacheKey($remoteId);

        $cacheItem = $this->cache->getItem($cacheKey);

        if ($cacheItem->isHit()) {
            return $cacheItem->get();
        }

        $resource = $this->gateway->get($remoteId);
        $cacheItem->set($resource);
        $cacheItem->expiresAfter($this->ttl);

        if ($this->isCacheTaggable()) {
            $tags = $this->getItemCacheTags(
                $remoteId->getType(),
                $remoteId->getResourceType(),
                $remoteId->getResourceId(),
            );

            if (!CloudinaryRemoteId::isLegacyRemoteId($resource->getRemoteId())) {
                $tags = array_values(array_unique(array_merge($tags, $this->getAssetCacheTags($resource->getRemoteId()))));
            }

            $cacheItem->tag($tags);
        }

        $this->cache->save($cacheItem);

        return $resource;
    }

    #[\Override]
    public function getByAssetId(string $assetId): RemoteResource
    {
        $cacheKey = $this->getAssetCacheKey($assetId);

        $cacheItem = $this->cache->getItem($cacheKey);

        if ($cacheItem->isHit()) {
            return $cacheItem->get();
        }

        $resource = $this->gateway->getByAssetId($assetId);
        $cacheItem->set($resource);
        $cacheItem->expiresAfter($this->ttl);

        if ($this->isCacheTaggable()) {
            $cacheItem->tag($this->getAssetCacheTags($assetId));
        }

        $this->cache->save($cacheItem);

        return $resource;
    }

    /**
     * Not cached, the check must see the current public ID.
     */
    #[\Override]
    public function resolve(CloudinaryRemoteId $remoteId): CloudinaryRemoteId
    {
        return $this->gateway->resolve($remoteId);
    }

    #[\Override]
    public function upload(string $fileUri, array $options): RemoteResource
    {
        $uploadResult = $this->gateway->upload($fileUri, $options);

        $this->invalidateResourceCache(CloudinaryRemoteId::fromResource($uploadResult, $this->folderMode));
        $this->invalidateResourceListCache();
        $this->invalidateFoldersCache();
        $this->invalidateTagsCache();

        return $uploadResult;
    }

    #[\Override]
    public function update(CloudinaryRemoteId $remoteId, array $options): void
    {
        $this->gateway->update($remoteId, $options);

        $this->invalidateResourceCache($remoteId);
        $this->invalidateResourceListCache();
        $this->invalidateTagsCache();
    }

    #[\Override]
    public function rename(CloudinaryRemoteId $fromRemoteId, CloudinaryRemoteId $toRemoteId): void
    {
        $this->gateway->rename($fromRemoteId, $toRemoteId);

        $this->invalidateResourceCache($fromRemoteId);
        $this->invalidateResourceListCache();
    }

    #[\Override]
    public function removeAllTagsFromResource(CloudinaryRemoteId $remoteId): void
    {
        $this->gateway->removeAllTagsFromResource($remoteId);

        $this->invalidateResourceCache($remoteId);
        $this->invalidateResourceListCache();
        $this->invalidateTagsCache();
    }

    #[\Override]
    public function delete(CloudinaryRemoteId $remoteId): void
    {
        $this->gateway->delete($remoteId);

        $this->invalidateResourceCache($remoteId);
        $this->invalidateResourceListCache();
    }

    #[\Override]
    public function getAuthenticatedUrl(CloudinaryRemoteId $remoteId, AuthToken $token): string
    {
        return $this->gateway->getAuthenticatedUrl($remoteId, $token);
    }

    #[\Override]
    public function getVariationUrl(CloudinaryRemoteId $remoteId, array $transformations, ?AuthToken $token = null): string
    {
        return $this->gateway->getVariationUrl($remoteId, $transformations, $token);
    }

    #[\Override]
    public function search(Query $query): Result
    {
        $cacheKey = $this->washKey(
            implode('-', [self::PROJECT_KEY, self::PROVIDER_KEY, self::SEARCH, (string) $query]),
        );

        $cacheItem = $this->cache->getItem($cacheKey);

        if ($cacheItem->isHit()) {
            return $cacheItem->get();
        }

        $result = $this->gateway->search($query);

        $cacheItem->set($result);
        $cacheItem->expiresAfter($this->ttl);

        if ($this->isCacheTaggable()) {
            $cacheItem->tag($this->getCacheTags(self::SEARCH));
        }

        $this->cache->save($cacheItem);

        return $result;
    }

    #[\Override]
    public function searchCount(Query $query): int
    {
        $cacheKey = $this->washKey(
            implode('-', [self::PROJECT_KEY, self::PROVIDER_KEY, self::SEARCH_COUNT, (string) $query]),
        );

        $cacheItem = $this->cache->getItem($cacheKey);

        if ($cacheItem->isHit()) {
            return $cacheItem->get();
        }

        $result = $this->gateway->searchCount($query);

        $cacheItem->set($result);
        $cacheItem->expiresAfter($this->ttl);

        if ($this->isCacheTaggable()) {
            $cacheItem->tag(
                $this->getCacheTags(self::SEARCH_COUNT),
            );
        }

        $this->cache->save($cacheItem);

        return $result;
    }

    #[\Override]
    public function listTags(): array
    {
        $cacheKey = $this->washKey(
            implode('-', [self::PROJECT_KEY, self::PROVIDER_KEY, self::TAG_LIST]),
        );

        $cacheItem = $this->cache->getItem($cacheKey);

        if ($cacheItem->isHit()) {
            return $cacheItem->get();
        }

        $list = $this->gateway->listTags();
        $cacheItem->set($list);
        $cacheItem->expiresAfter($this->ttl);

        if ($this->isCacheTaggable()) {
            $cacheItem->tag($this->getCacheTags(self::TAG_LIST));
        }

        $this->cache->save($cacheItem);

        return $list;
    }

    #[\Override]
    public function getVideoThumbnail(CloudinaryRemoteId $remoteId, array $options = [], ?AuthToken $token = null): string
    {
        return $this->gateway->getVideoThumbnail($remoteId, $options, $token);
    }

    #[\Override]
    public function getImageTag(CloudinaryRemoteId $remoteId, array $options = [], ?AuthToken $token = null): string
    {
        return $this->gateway->getImageTag($remoteId, $options, $token);
    }

    #[\Override]
    public function getVideoTag(CloudinaryRemoteId $remoteId, array $options = [], ?AuthToken $token = null): string
    {
        return $this->gateway->getVideoTag($remoteId, $options, $token);
    }

    #[\Override]
    public function getDownloadLink(CloudinaryRemoteId $remoteId, array $options = [], ?AuthToken $token = null): string
    {
        return $this->gateway->getDownloadLink($remoteId, $options, $token);
    }

    #[\Override]
    public function invalidateResourceListCache(): void
    {
        if (!$this->isCacheTaggable()) {
            return;
        }

        $tags = array_values(
            array_unique(
                array_merge(
                    $this->getCacheTags(self::SEARCH),
                    $this->getCacheTags(self::SEARCH_COUNT),
                    $this->getCacheTags(self::COUNT),
                    $this->getCacheTags(self::TAG_LIST),
                ),
            ),
        );

        unset($tags[array_search($this->getBaseTag(), $tags, true)]);

        $this->cache->invalidateTags($tags);
    }

    #[\Override]
    public function invalidateResourceCache(CloudinaryRemoteId $remoteId): void
    {
        // Without tags only the items of the resource itself can be invalidated. The item loaded by the asset ID
        // must not outlive a rename, a move in fixed folder mode reloads the resource by it.
        if (!$this->isCacheTaggable()) {
            $keys = [$this->getResourceCacheKey($remoteId)];

            if ($remoteId->getAssetId() !== null) {
                $keys[] = $this->getAssetCacheKey($remoteId->getAssetId());
            }

            $this->cache->deleteItems($keys);

            return;
        }

        $tags = $this->getItemCacheTags(
            $remoteId->getType(),
            $remoteId->getResourceType(),
            $remoteId->getResourceId(),
        );

        if ($remoteId->getAssetId() !== null) {
            $tags = array_merge($tags, $this->getAssetCacheTags($remoteId->getAssetId()));
        }

        $tags = array_values(array_unique($tags));

        unset($tags[array_search($this->getBaseTag(), $tags, true)]);

        $this->cache->invalidateTags(array_values($tags));
    }

    #[\Override]
    public function invalidateFoldersCache(): void
    {
        if (!$this->isCacheTaggable()) {
            return;
        }

        $tags = array_values(
            array_unique(
                array_merge(
                    $this->getCacheTags(self::FOLDER_LIST),
                    $this->getCacheTags(self::FOLDER_COUNT),
                ),
            ),
        );

        unset($tags[array_search($this->getBaseTag(), $tags, true)]);

        $this->cache->invalidateTags($tags);
    }

    #[\Override]
    public function invalidateTagsCache(): void
    {
        if (!$this->isCacheTaggable()) {
            return;
        }

        $tags = array_values(
            array_unique(
                array_merge(
                    $this->getCacheTags(self::TAG_LIST),
                ),
            ),
        );

        unset($tags[array_search($this->getBaseTag(), $tags, true)]);

        $this->cache->invalidateTags($tags);
    }

    private function isCacheTaggable(): bool
    {
        return $this->cache instanceof TagAwareAdapterInterface;
    }

    /**
     * All items will be tagged with this tag, so all cache can be invalidated at once.
     */
    private function getBaseTag(): string
    {
        $tagBase = [self::PROJECT_KEY, self::PROVIDER_KEY];

        return implode('-', $tagBase);
    }

    private function getCacheTags(string $type): array
    {
        return [
            $this->getBaseTag(),
            self::PROJECT_KEY . '-' . self::PROVIDER_KEY . '-' . $type,
        ];
    }

    private function getItemCacheTags(string $type, string $resourceType, string $resourceId): array
    {
        $tags = [
            $this->getBaseTag(),
            self::PROJECT_KEY . '-' . self::PROVIDER_KEY . '-' . self::RESOURCE_ID . '-' . $type . '-' . $resourceType . '-' . $resourceId,
        ];

        array_walk($tags, function (string &$tag): void {
            $tag = $this->washKey($tag);
        });

        return $tags;
    }

    /**
     * Resources loaded by the public ID are tagged with the asset ID too, so they're invalidated by either.
     */
    private function getAssetCacheTags(string $assetId): array
    {
        return [
            $this->getBaseTag(),
            $this->washKey(self::PROJECT_KEY . '-' . self::PROVIDER_KEY . '-' . self::ASSET_ID . '-' . $assetId),
        ];
    }

    private function getResourceCacheKey(CloudinaryRemoteId $remoteId): string
    {
        return $this->washKey(
            implode('-', [
                self::PROJECT_KEY,
                self::PROVIDER_KEY,
                self::RESOURCE_ID,
                $remoteId->getType(),
                $remoteId->getResourceType(),
                $remoteId->getResourceId(),
            ]),
        );
    }

    private function getAssetCacheKey(string $assetId): string
    {
        return $this->washKey(
            implode('-', [self::PROJECT_KEY, self::PROVIDER_KEY, self::ASSET_ID, $assetId]),
        );
    }

    private function washKey(string $key): string
    {
        $forbiddenCharacters = ['{', '}', '(', ')', '/', '\\', '@'];
        foreach ($forbiddenCharacters as $char) {
            $key = str_replace($char, '_', trim($key, $char));
        }

        return $key;
    }
}
