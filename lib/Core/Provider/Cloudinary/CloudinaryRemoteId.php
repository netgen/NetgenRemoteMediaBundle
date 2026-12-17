<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Core\Provider\Cloudinary;

use Netgen\RemoteMedia\API\Values\Folder;
use Netgen\RemoteMedia\API\Values\RemoteResource;
use Netgen\RemoteMedia\Exception\Cloudinary\InvalidRemoteIdException;
use Netgen\RemoteMedia\Exception\NotSupportedException;

use function array_pop;
use function count;
use function explode;
use function implode;
use function ltrim;
use function sprintf;
use function str_contains;
use function str_replace;

/**
 * Identifies a resource on Cloudinary.
 *
 * The asset ID never changes, it's the remote ID of the resource. The public ID (with the type and the
 * resource type) changes on rename, and in fixed folder mode on move, it's needed for delivery URLs and renames.
 *
 * The remote ID of 3.x (`type|resource_type|public_id`) is the legacy remote ID.
 */
final class CloudinaryRemoteId
{
    public function __construct(
        private readonly string $type,
        private readonly string $resourceType,
        private string $resourceId,
        private readonly string $folderMode = CloudinaryProvider::FOLDER_MODE_FIXED,
        private readonly ?string $assetId = null,
    ) {}

    public static function fromCloudinaryData(array $data, string $folderMode = CloudinaryProvider::FOLDER_MODE_FIXED): self
    {
        return new self(
            $data['type'] ?? 'upload',
            $data['resource_type'] ?? 'image',
            (string) ($data['public_id'] ?? $data['to_public_id']),
            $folderMode,
            ($data['asset_id'] ?? null) !== null ? (string) $data['asset_id'] : null,
        );
    }

    /**
     * Uses the provider data of the resource. A resource without provider data has a legacy remote ID.
     *
     * @throws InvalidRemoteIdException
     */
    public static function fromResource(RemoteResource $resource, string $folderMode = CloudinaryProvider::FOLDER_MODE_FIXED): self
    {
        $publicId = $resource->getProviderDataProperty('public_id');

        if ($publicId === null || $publicId === '') {
            return self::fromRemoteId($resource->getRemoteId(), $folderMode);
        }

        return new self(
            (string) ($resource->getProviderDataProperty('type') ?? 'upload'),
            (string) ($resource->getProviderDataProperty('resource_type') ?? 'image'),
            (string) $publicId,
            $folderMode,
            self::isLegacyRemoteId($resource->getRemoteId()) ? null : $resource->getRemoteId(),
        );
    }

    /**
     * Asset IDs are hexadecimal, a remote ID with "|" is a legacy remote ID.
     */
    public static function isLegacyRemoteId(string $remoteId): bool
    {
        return str_contains($remoteId, '|');
    }

    /**
     * Parses a legacy remote ID.
     *
     * @throws InvalidRemoteIdException
     */
    public static function fromRemoteId(string $remoteId, string $folderMode = CloudinaryProvider::FOLDER_MODE_FIXED): self
    {
        $parts = explode('|', $remoteId);

        if (count($parts) !== 3) {
            throw new InvalidRemoteIdException($remoteId);
        }

        return new self(
            $parts[0],
            $parts[1],
            $parts[2],
            $folderMode,
        );
    }

    /**
     * The asset ID, or the legacy remote ID if the asset ID is not known.
     */
    public function getRemoteId(): string
    {
        return $this->assetId ?? $this->getLegacyRemoteId();
    }

    public function getAssetId(): ?string
    {
        return $this->assetId;
    }

    public function getFolderMode(): string
    {
        return $this->folderMode;
    }

    public function getLegacyRemoteId(): string
    {
        $parts = [
            $this->type,
            $this->resourceType,
            $this->resourceId,
        ];

        return implode('|', $parts);
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getResourceType(): string
    {
        return $this->resourceType;
    }

    public function getResourceId(): string
    {
        return $this->resourceId;
    }

    /**
     * @return array{public_id: string, type: string, resource_type: string}
     */
    public function getProviderData(): array
    {
        return [
            'public_id' => $this->resourceId,
            'type' => $this->type,
            'resource_type' => $this->resourceType,
        ];
    }

    public function getFolder(): ?Folder
    {
        if ($this->folderMode !== CloudinaryProvider::FOLDER_MODE_FIXED) {
            throw new NotSupportedException('Cloudinary', sprintf('fetching folder from path in "%s" folder mode', $this->folderMode));
        }

        $resourceIdParts = explode('/', $this->resourceId);
        array_pop($resourceIdParts);

        if (count($resourceIdParts) === 0) {
            return null;
        }

        return Folder::fromPath(implode('/', $resourceIdParts));
    }

    public function move(?Folder $folder): self
    {
        if ($this->folderMode !== CloudinaryProvider::FOLDER_MODE_FIXED) {
            throw new NotSupportedException('Cloudinary', sprintf('moving to folder via public ID in %s folder mode', $this->folderMode));
        }

        $this->resourceId = $this->resolveNewResourceId($folder);

        return $this;
    }

    private function resolveNewResourceId(?Folder $folder): string
    {
        $resourceId = $this->getFolder() instanceof Folder
            ? ltrim(str_replace($this->getFolder()->getPath(), '', $this->resourceId), '/')
            : $this->resourceId;

        if (!$folder instanceof Folder) {
            return $resourceId;
        }

        return sprintf('%s/%s', $folder->getPath(), $resourceId);
    }
}
