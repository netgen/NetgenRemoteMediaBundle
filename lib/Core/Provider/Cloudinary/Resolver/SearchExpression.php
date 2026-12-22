<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Core\Provider\Cloudinary\Resolver;

use Netgen\RemoteMedia\API\Search\Query;
use Netgen\RemoteMedia\API\Values\RemoteResource;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\CloudinaryProvider;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\CloudinaryRemoteId;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\Converter\ResourceType as ResourceTypeConverter;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\Converter\VisibilityType as VisibilityTypeConverter;

use function array_filter;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function array_walk;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function mb_substr;
use function sprintf;

final readonly class SearchExpression
{
    public function __construct(
        private ResourceTypeConverter $resourceTypeConverter,
        private VisibilityTypeConverter $visibilityTypeConverter,
        private string $folderMode,
    ) {}

    public function resolve(Query $query): string
    {
        $expressions = [];

        $expressions[] = $this->resolveResourceTypes($query);
        $expressions[] = $this->resolveFormats($query);
        $expressions[] = $this->resolveSearchQuery($query);
        $expressions[] = $this->resolveFolders($query);
        $expressions[] = $this->resolveTypes($query);
        $expressions[] = $this->resolveTags($query);
        $expressions[] = $this->resolveResourceIds($query);
        $expressions[] = $this->resolveMd5s($query);
        $expressions[] = $this->resolveContext($query);

        return implode(' AND ', array_filter($expressions));
    }

    /**
     * Expression which matches the resources in the folder and in its subfolders.
     */
    public function resolveFolderWithSubfolders(string $folder): string
    {
        $key = $this->folderMode === CloudinaryProvider::FOLDER_MODE_DYNAMIC ? 'asset_folder' : 'folder';

        return sprintf('%s:%s/*', $key, $folder);
    }

    private function resolveTypes(Query $query): ?string
    {
        if (count($query->getVisibilities()) === 0) {
            return null;
        }

        $types = array_unique(
            array_map(
                $this->visibilityTypeConverter->toCloudinaryType(...),
                $query->getVisibilities(),
            ),
        );

        $types = array_map(static fn ($value): string => sprintf('type:"%s"', $value), array_unique($types));

        return '(' . implode(' OR ', $types) . ')';
    }

    private function resolveResourceTypes(Query $query): ?string
    {
        if (count($query->getTypes()) === 0) {
            return null;
        }

        $resourceTypes = array_unique(
            array_map(
                $this->resourceTypeConverter->toCloudinaryType(...),
                $query->getTypes(),
            ),
        );

        $newResourceTypes = [];
        foreach ($resourceTypes as $resourceType) {
            $resourceTypeParts = array_values(explode('|', $resourceType));

            if (count($resourceTypeParts) === 1) {
                $newResourceTypes[] = $resourceType;

                continue;
            }

            $newResourceTypes = array_merge(array_values($newResourceTypes), array_values($resourceTypeParts));
        }

        $resourceTypes = array_map(static fn ($value): string => sprintf('resource_type:"%s"', $value), array_unique($newResourceTypes));

        return '(' . implode(' OR ', $resourceTypes) . ')';
    }

    private function resolveFormats(Query $query): ?string
    {
        if (count($query->getTypes()) === 0) {
            return null;
        }

        $formats = [];
        foreach ($query->getTypes() as $type) {
            switch ($type) {
                case RemoteResource::TYPE_IMAGE:
                    $formats = array_merge($formats, $this->resolveImageFormats($query));

                    break;

                case RemoteResource::TYPE_DOCUMENT:
                    $formats = array_merge($formats, $this->resolveDocumentFormats($query));

                    break;

                case RemoteResource::TYPE_VIDEO:
                    $formats = array_merge($formats, $this->resolveVideoFormats($query));

                    break;

                case RemoteResource::TYPE_AUDIO:
                    $formats = array_merge($formats, $this->resolveAudioFormats($query));

                    break;

                default:
                    $formats = array_merge($formats, $this->resolveOtherFormats($query));
            }
        }

        $formats = array_unique($formats);
        $notFormats = [];
        foreach ($formats as $key => $format) {
            if (mb_substr($format, 0, 1) === '!') {
                unset($formats[$key]);
                $notFormats[] = mb_substr($format, 1);
            }
        }

        $formats = array_map(static fn ($value): string => sprintf('format="%s"', $value), $formats);
        $notFormats = array_map(static fn (string $value): string => sprintf('(!format="%s")', $value), $notFormats);

        $parts = [];

        if (count($formats) > 0) {
            $parts[] = '(' . implode(' OR ', $formats) . ')';
        }

        if (count($notFormats) > 0) {
            $parts[] = '(' . implode(' AND ', $notFormats) . ')';
        }

        if (count($parts) === 0) {
            return null;
        }

        return '(' . implode(' AND ', $parts) . ')';
    }

    private function resolveImageFormats(Query $query): array
    {
        if (in_array(RemoteResource::TYPE_DOCUMENT, $query->getTypes(), true)) {
            return [];
        }

        return array_map(
            static fn (string $format): string => '!' . $format,
            $this->resourceTypeConverter->getDocumentFormats(),
        );
    }

    private function resolveDocumentFormats(Query $query): array
    {
        if (in_array(RemoteResource::TYPE_IMAGE, $query->getTypes(), true)) {
            return [];
        }

        return $this->resourceTypeConverter->getDocumentFormats();
    }

    private function resolveVideoFormats(Query $query): array
    {
        if (in_array(RemoteResource::TYPE_AUDIO, $query->getTypes(), true)) {
            return [];
        }

        return array_map(
            static fn (string $format): string => '!' . $format,
            $this->resourceTypeConverter->getAudioFormats(),
        );
    }

    private function resolveAudioFormats(Query $query): array
    {
        if (in_array(RemoteResource::TYPE_VIDEO, $query->getTypes(), true)) {
            return [];
        }

        return $this->resourceTypeConverter->getAudioFormats();
    }

    private function resolveOtherFormats(Query $query): array
    {
        if (in_array(RemoteResource::TYPE_DOCUMENT, $query->getTypes(), true)) {
            return [];
        }

        return array_map(
            static fn (string $format): string => '!' . $format,
            $this->resourceTypeConverter->getDocumentFormats(),
        );
    }

    private function resolveSearchQuery(Query $query): ?string
    {
        if (!is_string($query->getQuery()) || $query->getQuery() === '') {
            return null;
        }

        return sprintf('%s*', $query->getQuery());
    }

    private function resolveFolders(Query $query): ?string
    {
        if (count($query->getFolders()) === 0) {
            return null;
        }

        $key = $this->folderMode === CloudinaryProvider::FOLDER_MODE_DYNAMIC ? 'asset_folder' : 'folder';

        $folders = array_map(static fn ($value): string => sprintf('%s:"%s"', $key, $value), $query->getFolders());

        return '(' . implode(' OR ', $folders) . ')';
    }

    private function resolveTags(Query $query): ?string
    {
        if (count($query->getTags()) === 0) {
            return null;
        }

        $tags = array_map(static fn ($value): string => sprintf('tags:"%s"', $value), $query->getTags());

        return '(' . implode(' OR ', $tags) . ')';
    }

    /**
     * Remote IDs are asset IDs. Legacy remote IDs (`type|resource_type|public_id`) are searched by the public ID.
     */
    private function resolveResourceIds(Query $query): ?string
    {
        if (count($query->getRemoteIds()) === 0) {
            return null;
        }

        $conditions = [];
        foreach (array_unique($query->getRemoteIds()) as $remoteId) {
            $conditions[] = CloudinaryRemoteId::isLegacyRemoteId($remoteId)
                ? sprintf('public_id:"%s"', CloudinaryRemoteId::fromRemoteId($remoteId, $this->folderMode)->getResourceId())
                : sprintf('asset_id="%s"', $remoteId);
        }

        return '(' . implode(' OR ', array_unique($conditions)) . ')';
    }

    private function resolveMd5s(Query $query): ?string
    {
        if (count($query->getMd5s()) === 0) {
            return null;
        }

        $md5s = array_map(static fn ($value): string => sprintf('etag="%s"', $value), $query->getMd5s());

        return '(' . implode(' OR ', $md5s) . ')';
    }

    private function resolveContext(Query $query): ?string
    {
        if (count($query->getContext()) === 0) {
            return null;
        }

        $context = $query->getContext();

        array_walk(
            $context,
            static function (&$value, $key): void { $value = is_array($value) ? $value : [$value]; },
        );

        $newContext = [];
        foreach ($context as $key => $values) {
            $newContext[] = ('(context.' . $key . '="' . implode('" OR context.' . $key . '="', $values) . '")');
        }

        return '(' . implode(' AND ', $newContext) . ')';
    }
}
