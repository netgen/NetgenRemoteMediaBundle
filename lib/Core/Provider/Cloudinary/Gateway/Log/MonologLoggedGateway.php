<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Core\Provider\Cloudinary\Gateway\Log;

use Netgen\RemoteMedia\API\Search\Query;
use Netgen\RemoteMedia\API\Search\Result;
use Netgen\RemoteMedia\API\Values\AuthToken;
use Netgen\RemoteMedia\API\Values\RemoteResource;
use Netgen\RemoteMedia\API\Values\StatusData;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\CloudinaryRemoteId;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\GatewayInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class MonologLoggedGateway implements GatewayInterface
{
    public function __construct(
        private readonly GatewayInterface $gateway,
        private ?LoggerInterface $logger
    ) {
        $this->logger ??= new NullLogger();
    }

    #[\Override]
    public function usage(): StatusData
    {
        $this->logger->info('[API][LIMITED] usage() -> Cloudinary\Api::usage()');

        return $this->gateway->usage();
    }

    #[\Override]
    public function isEncryptionEnabled(): bool
    {
        $this->logger->info('[INTERNAL][FREE] isEncryptionEnabled()');

        return $this->gateway->isEncryptionEnabled();
    }

    #[\Override]
    public function countResources(): int
    {
        $this->logger->info('[API][LIMITED] countResources() -> Cloudinary\Api::usage()');

        return $this->gateway->countResources();
    }

    #[\Override]
    public function countResourcesInFolder(string $folder): int
    {
        $this->logger->info("[API][LIMITED] countResourcesInFolder(\"{$folder}\") -> Cloudinary\\Search::execute()");

        return $this->gateway->countResourcesInFolder($folder);
    }

    #[\Override]
    public function listFolders(): array
    {
        $this->logger->info('[API][LIMITED] listFolders() -> Cloudinary\Api::root_folders()');

        return $this->gateway->listFolders();
    }

    #[\Override]
    public function listSubFolders(string $parentFolder): array
    {
        $this->logger->info("[API][LIMITED] listSubFolders(\"{$parentFolder}\") -> Cloudinary\\Api::subfolders(\"{$parentFolder}\")");

        return $this->gateway->listSubFolders($parentFolder);
    }

    #[\Override]
    public function createFolder(string $path): void
    {
        $this->logger->info("[API][LIMITED] createFolder(\"{$path}\") -> Cloudinary\\Api::create_folder(\"{$path}\")");

        $this->gateway->createFolder($path);
    }

    #[\Override]
    public function get(CloudinaryRemoteId $remoteId): RemoteResource
    {
        $this->logger->info("[API][LIMITED] get(\"{$remoteId->getRemoteId()}\") -> Cloudinary\\Api::resource(\"{$remoteId->getRemoteId()}\")");

        return $this->gateway->get($remoteId);
    }

    #[\Override]
    public function getByAssetId(string $assetId): RemoteResource
    {
        $this->logger->info("[API][LIMITED] getByAssetId(\"{$assetId}\") -> Cloudinary\\Api::resource_by_asset_id(\"{$assetId}\")");

        return $this->gateway->getByAssetId($assetId);
    }

    #[\Override]
    public function resolve(CloudinaryRemoteId $remoteId): CloudinaryRemoteId
    {
        $this->logger->info("[API][FREE] resolve(\"{$remoteId->getRemoteId()}\") -> Cloudinary\\Uploader::explicit(\"{$remoteId->getLegacyRemoteId()}\"), Cloudinary\\Api::resource_by_asset_id(\"{$remoteId->getRemoteId()}\") [API][LIMITED] if the public ID changed");

        return $this->gateway->resolve($remoteId);
    }

    #[\Override]
    public function upload(string $fileUri, array $options): RemoteResource
    {
        $this->logger->info("[API][FREE] upload(\"{$fileUri}\") -> Cloudinary\\Uploader::upload(\"{$fileUri}\")");

        return $this->gateway->upload($fileUri, $options);
    }

    #[\Override]
    public function update(CloudinaryRemoteId $remoteId, array $options): void
    {
        $this->logger->info("[API][FREE] update(\"{$remoteId->getRemoteId()}\") -> Cloudinary\\Uploader::explicit(\"{$remoteId->getLegacyRemoteId()}\")");

        $this->gateway->update($remoteId, $options);
    }

    #[\Override]
    public function rename(CloudinaryRemoteId $fromRemoteId, CloudinaryRemoteId $toRemoteId): void
    {
        $this->logger->info("[API][FREE] rename(\"{$fromRemoteId->getRemoteId()}\", \"{$toRemoteId->getRemoteId()}\") -> Cloudinary\\Uploader::explicit(\"{$fromRemoteId->getRemoteId()}\")");

        $this->gateway->rename($fromRemoteId, $toRemoteId);
    }

    #[\Override]
    public function removeAllTagsFromResource(CloudinaryRemoteId $remoteId): void
    {
        $this->logger->info("[API][FREE] removeAllTagsFromResource(\"{$remoteId->getRemoteId()}\") -> Cloudinary\\Api::remove_all_tags(\"{$remoteId->getRemoteId()}\")");

        $this->gateway->removeAllTagsFromResource($remoteId);
    }

    #[\Override]
    public function delete(CloudinaryRemoteId $remoteId): void
    {
        $this->logger->info(
            $remoteId->getAssetId() !== null
                ? "[API][FREE] delete(\"{$remoteId->getRemoteId()}\") -> Cloudinary\\Uploader::destroy_by_asset_id(\"{$remoteId->getAssetId()}\")"
                : "[API][FREE] delete(\"{$remoteId->getRemoteId()}\") -> Cloudinary\\Uploader::destroy(\"{$remoteId->getRemoteId()}\")",
        );

        $this->gateway->delete($remoteId);
    }

    #[\Override]
    public function getAuthenticatedUrl(CloudinaryRemoteId $remoteId, AuthToken $token): string
    {
        $this->logger->info("[INTERNAL][FREE] getAuthenticatedUrl(\"{$remoteId->getRemoteId()}\") -> Media::fromParams(\"{$remoteId->getRemoteId()}\")");

        return $this->gateway->getAuthenticatedUrl($remoteId, $token);
    }

    #[\Override]
    public function getVariationUrl(CloudinaryRemoteId $remoteId, array $transformations, ?AuthToken $token = null): string
    {
        $this->logger->info("[INTERNAL][FREE] getVariationUrl(\"{$remoteId->getRemoteId()}\") -> Media::fromParams(\"{$remoteId->getRemoteId()}\")");

        return $this->gateway->getVariationUrl($remoteId, $transformations, $token);
    }

    #[\Override]
    public function search(Query $query): Result
    {
        $this->logger->info("[API][LIMITED] search(\"{$query}\") -> Cloudinary\\Search::execute(\"{$query}\")");

        return $this->gateway->search($query);
    }

    #[\Override]
    public function searchCount(Query $query): int
    {
        $this->logger->info("[API][LIMITED] searchCount(\"{$query}\") -> Cloudinary\\Search::execute(\"{$query}\")");

        return $this->gateway->searchCount($query);
    }

    #[\Override]
    public function listTags(): array
    {
        $this->logger->info('[API][LIMITED] listTags() -> Cloudinary\Api::tags()');

        return $this->gateway->listTags();
    }

    #[\Override]
    public function getVideoThumbnail(CloudinaryRemoteId $remoteId, array $options = [], ?AuthToken $token = null): string
    {
        $this->logger->info("[INTERNAL][FREE] getVideoThumbnail(\"{$remoteId->getRemoteId()}\") -> Image::fromParams(\"{$remoteId->getRemoteId()}\")");

        return $this->gateway->getVideoThumbnail($remoteId, $options, $token);
    }

    #[\Override]
    public function getImageTag(CloudinaryRemoteId $remoteId, array $options = [], ?AuthToken $token = null): string
    {
        $this->logger->info("[INTERNAL][FREE] getImageTag(\"{$remoteId->getRemoteId()}\") -> ImageTag::fromParams(\"{$remoteId->getRemoteId()}\")");

        return $this->gateway->getImageTag($remoteId, $options, $token);
    }

    #[\Override]
    public function getVideoTag(CloudinaryRemoteId $remoteId, array $options = [], ?AuthToken $token = null): string
    {
        $this->logger->info("[INTERNAL][FREE] getVideoTag(\"{$remoteId->getRemoteId()}\") -> VideoTag::fromParams(\"{$remoteId->getRemoteId()}\")");

        return $this->gateway->getVideoTag($remoteId, $options, $token);
    }

    #[\Override]
    public function getDownloadLink(CloudinaryRemoteId $remoteId, array $options = [], ?AuthToken $token = null): string
    {
        $this->logger->info("[INTERNAL][FREE] getDownloadLink(\"{$remoteId->getRemoteId()}\") -> Media::fromParams(\"{$remoteId->getRemoteId()}\")");

        return $this->gateway->getDownloadLink($remoteId, $options, $token);
    }
}
