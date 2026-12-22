<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Core\Provider\Cloudinary\Gateway;

use Cloudinary\Api\Admin\AdminApi;
use Cloudinary\Api\Exception\BadRequest as CloudinaryBadRequest;
use Cloudinary\Api\Exception\NotFound as CloudinaryNotFound;
use Cloudinary\Api\Search\SearchApi;
use Cloudinary\Asset\Image;
use Cloudinary\Asset\Media;
use Cloudinary\Configuration\Configuration;
use Cloudinary\Tag\ImageTag;
use Cloudinary\Tag\VideoTag;
use Netgen\RemoteMedia\API\Factory\RemoteResource as RemoteResourceFactoryInterface;
use Netgen\RemoteMedia\API\Factory\SearchResult as SearchResultFactoryInterface;
use Netgen\RemoteMedia\API\Search\Query;
use Netgen\RemoteMedia\API\Search\Result;
use Netgen\RemoteMedia\API\Values\AuthToken;
use Netgen\RemoteMedia\API\Values\Folder;
use Netgen\RemoteMedia\API\Values\RemoteResource;
use Netgen\RemoteMedia\API\Values\StatusData;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\CloudinaryRemoteId;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\GatewayInterface;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\Resolver\AuthToken as AuthTokenResolver;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\Resolver\SearchExpression as SearchExpressionResolver;
use Netgen\RemoteMedia\Exception\FolderNotFoundException;
use Netgen\RemoteMedia\Exception\RemoteResourceExistsException;
use Netgen\RemoteMedia\Exception\RemoteResourceNotFoundException;

use function array_map;
use function array_merge;
use function count;
use function date;
use function floor;
use function is_array;
use function log;
use function max;
use function min;
use function round;

final class CloudinaryApiGateway implements GatewayInterface
{
    private AdminApi $adminApi;

    private UploadApi $uploadApi;

    private SearchApi $searchApi;

    public function __construct(
        Configuration $configuration,
        private readonly RemoteResourceFactoryInterface $remoteResourceFactory,
        private readonly SearchResultFactoryInterface $searchResultFactory,
        private readonly SearchExpressionResolver $searchExpressionResolver,
        private readonly AuthTokenResolver $authTokenResolver
    ) {
        $this->adminApi = new AdminApi($configuration);
        $this->uploadApi = new UploadApi($configuration);
        $this->searchApi = new SearchApi($configuration);
    }

    public function setServices(
        AdminApi $adminApi,
        UploadApi $uploadApi,
        SearchApi $searchApi,
    ): void {
        $this->adminApi = $adminApi;
        $this->uploadApi = $uploadApi;
        $this->searchApi = $searchApi;
    }

    #[\Override]
    public function usage(): StatusData
    {
        $usage = $this->adminApi->usage();

        return new StatusData([
            'plan' => $usage['plan'],
            'rate_limit_allowed' => $usage->rateLimitAllowed,
            'rate_limit_remaining' => $usage->rateLimitRemaining,
            'rate_limit_reset_at' => $usage->rateLimitResetAt !== false ? date('d.m.Y H:i:s', $usage->rateLimitResetAt) : null,
            'objects' => $usage['objects']['usage'],
            'resources' => $usage['resources'],
            'derived_resources' => $usage['derived_resources'],
            'transformations_usage' => $usage['transformations']['usage'],
            'transformations_credit_usage' => $usage['transformations']['credits_usage'] ?? null,
            'storage_usage' => $this->formatBytes($usage['storage']['usage']),
            'storage_credit_usage' => $usage['storage']['credits_usage'] ?? null,
            'bandwidth_usage' => $this->formatBytes($usage['bandwidth']['usage']),
            'bandwidth_credit_usage' => $usage['bandwidth']['credits_usage'] ?? null,
            'credits_usage' => $usage['credits']['usage'] ?? null,
            'credits_limit' => $usage['credits']['limit'] ?? null,
            'credits_usage_percent' => $usage['credits']['used_percent'] ?? null,
        ]);
    }

    #[\Override]
    public function isEncryptionEnabled(): bool
    {
        return $this->authTokenResolver->hasEncryptionKey();
    }

    #[\Override]
    public function countResources(): int
    {
        $usage = $this->adminApi->usage();

        return (int) $usage['resources'];
    }

    #[\Override]
    public function countResourcesInFolder(string $folder): int
    {
        $search = $this->searchApi
            ->expression($this->searchExpressionResolver->resolveFolderWithSubfolders($folder))
            ->maxResults(0);

        $response = $search->execute();

        return (int) $response['total_count'];
    }

    #[\Override]
    public function listFolders(): array
    {
        return array_map(
            static fn (array $value) => $value['path'],
            $this->adminApi
                ->rootFolders()
                ->getArrayCopy()['folders'],
        );
    }

    #[\Override]
    public function listSubFolders(string $parentFolder): array
    {
        try {
            return array_map(
                static fn (array $value) => $value['path'],
                $this->adminApi
                    ->subFolders($parentFolder)
                    ->getArrayCopy()['folders'],
            );
        } catch (CloudinaryNotFound) {
            throw new FolderNotFoundException(Folder::fromPath($parentFolder));
        }
    }

    #[\Override]
    public function createFolder(string $path): void
    {
        $this->adminApi->createFolder($path);
    }

    #[\Override]
    public function get(CloudinaryRemoteId $remoteId): RemoteResource
    {
        try {
            $response = $this->adminApi->asset(
                $remoteId->getResourceId(),
                [
                    'type' => $remoteId->getType(),
                    'resource_type' => $remoteId->getResourceType(),
                    'media_metadata' => true,
                    'image_metadata' => true,
                    'exif' => true,
                ],
            );

            return $this->remoteResourceFactory->create((array) $response);
        } catch (CloudinaryNotFound) {
            throw new RemoteResourceNotFoundException($remoteId->getRemoteId());
        }
    }

    #[\Override]
    public function getByAssetId(string $assetId): RemoteResource
    {
        try {
            $response = $this->adminApi->assetByAssetId(
                $assetId,
                [
                    'media_metadata' => true,
                    'image_metadata' => true,
                    'exif' => true,
                ],
            );

            return $this->remoteResourceFactory->create((array) $response);
        } catch (CloudinaryNotFound) {
            throw new RemoteResourceNotFoundException($assetId);
        }
    }

    #[\Override]
    public function resolve(CloudinaryRemoteId $remoteId): CloudinaryRemoteId
    {
        $assetId = $remoteId->getAssetId();

        if ($assetId === null) {
            return $remoteId;
        }

        try {
            $response = $this->uploadApi->explicit(
                $remoteId->getResourceId(),
                [
                    'type' => $remoteId->getType(),
                    'resource_type' => $remoteId->getResourceType(),
                ],
            );

            if (($response['asset_id'] ?? null) === $assetId) {
                return $remoteId;
            }
        } catch (CloudinaryNotFound) {
        }

        try {
            $response = $this->adminApi->assetByAssetId($assetId);
        } catch (CloudinaryNotFound) {
            throw new RemoteResourceNotFoundException($assetId);
        }

        return CloudinaryRemoteId::fromCloudinaryData((array) $response, $remoteId->getFolderMode());
    }

    #[\Override]
    public function upload(string $fileUri, array $options): RemoteResource
    {
        $response = $this->uploadApi->upload($fileUri, $options);
        $resource = $this->remoteResourceFactory->create((array) $response);

        if (($response['existing'] ?? false) !== false) {
            throw new RemoteResourceExistsException($resource);
        }

        return $resource;
    }

    #[\Override]
    public function update(CloudinaryRemoteId $remoteId, array $options): void
    {
        $options['type'] = $remoteId->getType();
        $options['resource_type'] = $remoteId->getResourceType();

        try {
            $this->uploadApi->explicit($remoteId->getResourceId(), $options);
        } catch (CloudinaryNotFound) {
            throw new RemoteResourceNotFoundException($remoteId->getRemoteId());
        }
    }

    #[\Override]
    public function rename(CloudinaryRemoteId $fromRemoteId, CloudinaryRemoteId $toRemoteId): void
    {
        $options = [
            'type' => $toRemoteId->getType(),
            'resource_type' => $toRemoteId->getResourceType(),
            'invalidate' => true,
        ];

        try {
            $this->uploadApi->rename($fromRemoteId->getResourceId(), $toRemoteId->getResourceId(), $options);
        } catch (CloudinaryNotFound) {
            throw new RemoteResourceNotFoundException($fromRemoteId->getRemoteId());
        } catch (CloudinaryBadRequest $e) {
            try {
                throw new RemoteResourceExistsException($this->get($toRemoteId));
            } catch (CloudinaryNotFound) {
                throw $e;
            }
        }
    }

    #[\Override]
    public function removeAllTagsFromResource(CloudinaryRemoteId $remoteId): void
    {
        $options = [
            'type' => $remoteId->getType(),
            'resource_type' => $remoteId->getResourceType(),
        ];

        try {
            $this->uploadApi->removeAllTags([$remoteId->getResourceId()], $options);
        } catch (CloudinaryNotFound) {
            throw new RemoteResourceNotFoundException($remoteId->getRemoteId());
        }
    }

    #[\Override]
    public function delete(CloudinaryRemoteId $remoteId): void
    {
        if ($remoteId->getAssetId() !== null) {
            $this->uploadApi->destroyByAssetId($remoteId->getAssetId(), ['invalidate' => true]);

            return;
        }

        $options = [
            'invalidate' => true,
            'type' => $remoteId->getType(),
            'resource_type' => $remoteId->getResourceType(),
        ];

        $this->uploadApi->destroy($remoteId->getResourceId(), $options);
    }

    #[\Override]
    public function getAuthenticatedUrl(CloudinaryRemoteId $remoteId, AuthToken $token): string
    {
        $options = array_merge(
            [
                'type' => $remoteId->getType(),
                'resource_type' => $remoteId->getResourceType(),
                'secure' => true,
            ],
            $this->authTokenResolver->resolve($token),
        );

        return (string) Media::fromParams($remoteId->getResourceId(), $options)->toUrl();
    }

    #[\Override]
    public function getVariationUrl(CloudinaryRemoteId $remoteId, array $transformations, ?AuthToken $token = null): string
    {
        $options = [
            'type' => $remoteId->getType(),
            'resource_type' => $remoteId->getResourceType(),
            'transformation' => $transformations,
            'secure' => true,
        ];

        if ($token instanceof AuthToken) {
            $options = array_merge(
                $options,
                $this->authTokenResolver->resolve($token),
            );
        }

        return (string) Media::fromParams($remoteId->getResourceId(), $options)->toUrl();
    }

    #[\Override]
    public function search(Query $query): Result
    {
        $search = $this->searchApi
            ->expression($this->searchExpressionResolver->resolve($query))
            ->maxResults($query->getLimit())
            ->withField('context')
            ->withField('tags');

        if ($query->getNextCursor() !== null) {
            $search->nextCursor($query->getNextCursor());
        }

        $response = $search->execute();

        return $this->searchResultFactory->create($response);
    }

    #[\Override]
    public function searchCount(Query $query): int
    {
        $search = $this->searchApi
            ->expression($this->searchExpressionResolver->resolve($query))
            ->maxResults(0);

        $response = $search->execute();

        return $response['total_count'] ?? 0;
    }

    #[\Override]
    public function listTags(): array
    {
        $options = [
            'max_results' => 500,
        ];

        $tags = [];
        do {
            $result = $this->adminApi->tags($options);
            $tags = array_merge($tags, $result['tags']);
            $nextCursor = $result['next_cursor'] ?? null;

            if ($nextCursor !== null) {
                $options['next_cursor'] = $nextCursor;
            }
        } while ($nextCursor);

        return $tags;
    }

    #[\Override]
    public function getVideoThumbnail(CloudinaryRemoteId $remoteId, array $options = [], ?AuthToken $token = null): string
    {
        $options['type'] = $remoteId->getType();
        $options['resource_type'] = $remoteId->getResourceType();
        $options['secure'] = true;

        if ($token instanceof AuthToken) {
            $options = array_merge(
                $options,
                $this->authTokenResolver->resolve($token),
            );
        }

        if (!is_array($options['transformation'] ?? null)) {
            $options['transformation'] = [];
        }

        $options['transformation']['fetch_format'] = 'jpg';

        return (string) Image::fromParams($remoteId->getResourceId(), $options)->toUrl();
    }

    #[\Override]
    public function getImageTag(CloudinaryRemoteId $remoteId, array $options = [], ?AuthToken $token = null): string
    {
        $options['type'] = $remoteId->getType();
        $options['resource_type'] = $remoteId->getResourceType();
        $options['secure'] = true;

        if ($token instanceof AuthToken) {
            $options = array_merge(
                $options,
                $this->authTokenResolver->resolve($token),
            );
        }

        return ImageTag::fromParams($remoteId->getResourceId(), $options)->toTag();
    }

    #[\Override]
    public function getVideoTag(CloudinaryRemoteId $remoteId, array $options = [], ?AuthToken $token = null): string
    {
        $options['type'] = $remoteId->getType();
        $options['resource_type'] = $remoteId->getResourceType();
        $options['secure'] = true;

        if ($token instanceof AuthToken) {
            $options = array_merge(
                $options,
                $this->authTokenResolver->resolve($token),
            );
        }

        return VideoTag::fromParams($remoteId->getResourceId(), $options)->toTag();
    }

    #[\Override]
    public function getDownloadLink(CloudinaryRemoteId $remoteId, array $options = [], ?AuthToken $token = null): string
    {
        $options['type'] = $remoteId->getType();
        $options['resource_type'] = $remoteId->getResourceType();
        $options['secure'] = true;

        if ($token instanceof AuthToken) {
            $options = array_merge(
                $options,
                $this->authTokenResolver->resolve($token),
            );
        }

        return (string) Media::fromParams($remoteId->getResourceId(), $options)->toUrl();
    }

    private function formatBytes(int $bytes, int $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'YB'];

        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);

        $bytes /= 1024 ** $pow;

        return round($bytes, $precision) . ' ' . $units[$pow];
    }
}
