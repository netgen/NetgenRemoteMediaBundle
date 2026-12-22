<?php

declare(strict_types=1);

namespace Netgen\Bundle\RemoteMediaBundle\Tests\Controller\Callback\Cloudinary;

use Doctrine\Common\Collections\AbstractLazyCollection;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\Common\Collections\Criteria;
use Doctrine\Common\Collections\Selectable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Netgen\Bundle\RemoteMediaBundle\Controller\Callback\Cloudinary\Notify as NotifyController;
use Netgen\RemoteMedia\API\ProviderInterface;
use Netgen\RemoteMedia\API\Values\Folder;
use Netgen\RemoteMedia\API\Values\RemoteResource;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\CacheableGatewayInterface;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\CloudinaryProvider;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\CloudinaryRemoteId;
use Netgen\RemoteMedia\Core\RequestVerifierInterface;
use Netgen\RemoteMedia\Event\Cloudinary\NotificationReceivedEvent;
use Netgen\RemoteMedia\Exception\RemoteResourceNotFoundException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function array_map;
use function json_encode;

/**
 * The payloads follow the examples in https://cloudinary.com/documentation/notifications.
 */
#[CoversClass(NotifyController::class)]
final class NotifyTest extends TestCase
{
    private const string ASSET_ID = 'ede59e6d3befdc65a8adc2f381c0f96f';

    private CacheableGatewayInterface&MockObject $gateway;

    private MockObject&ProviderInterface $provider;

    private MockObject&RequestVerifierInterface $signatureVerifier;

    private EntityRepository&MockObject $repository;

    private EventDispatcherInterface&MockObject $eventDispatcher;

    /**
     * Stored resources by remote ID, as the provider finds them.
     *
     * @var array<string, RemoteResource>
     */
    private array $resources = [];

    /**
     * Resources stored before 4.0, by the legacy remote ID they still have as the remote ID.
     *
     * @var array<string, RemoteResource>
     */
    private array $notMigratedResources = [];

    /** @var RemoteResource[] */
    private array $stored = [];

    /** @var RemoteResource[] */
    private array $removed = [];

    /** @var CloudinaryRemoteId[] */
    private array $invalidatedResources = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->gateway = $this->createMock(CacheableGatewayInterface::class);
        $this->provider = $this->createMock(ProviderInterface::class);
        $this->signatureVerifier = $this->createMock(RequestVerifierInterface::class);
        $this->repository = $this->createMock(EntityRepository::class);
        $this->eventDispatcher = $this->createMock(EventDispatcherInterface::class);

        $this->signatureVerifier->method('verify')->willReturn(true);

        $this->provider
            ->method('loadByRemoteId')
            ->willReturnCallback(
                fn (string $remoteId): RemoteResource => $this->resources[$remoteId]
                    ?? throw new RemoteResourceNotFoundException($remoteId),
            );

        $this->provider
            ->method('store')
            ->willReturnCallback(function (RemoteResource $resource): RemoteResource {
                $this->stored[] = $resource;

                return $resource;
            });

        $this->provider
            ->method('remove')
            ->willReturnCallback(function (RemoteResource $resource): void {
                $this->removed[] = $resource;
            });

        $this->repository
            ->method('findOneBy')
            ->willReturnCallback(function (array $criteria): ?RemoteResource {
                if (isset($criteria['remoteId'])) {
                    return $this->notMigratedResources[$criteria['remoteId']] ?? null;
                }

                foreach ([...$this->resources, ...$this->notMigratedResources] as $resource) {
                    if ($resource->getLegacyRemoteId() === ($criteria['legacyRemoteId'] ?? null)) {
                        return $resource;
                    }
                }

                return null;
            });

        $this->gateway
            ->method('getDownloadLink')
            ->willReturnCallback(
                static fn (CloudinaryRemoteId $remoteId): string => 'https://res.cloudinary.com/demo/' . $remoteId->getResourceType() . '/' . $remoteId->getType() . '/' . $remoteId->getResourceId(),
            );

        $this->gateway
            ->method('invalidateResourceCache')
            ->willReturnCallback(function (CloudinaryRemoteId $remoteId): void {
                $this->invalidatedResources[] = $remoteId;
            });
    }

    public function testUnverified(): void
    {
        $signatureVerifier = $this->createMock(RequestVerifierInterface::class);
        $signatureVerifier->method('verify')->willReturn(false);

        $this->provider->expects(self::never())->method('store');

        $controller = new NotifyController(
            $this->gateway,
            $this->provider,
            $signatureVerifier,
            $this->createMock(EntityManagerInterface::class),
            $this->eventDispatcher,
            CloudinaryProvider::FOLDER_MODE_FIXED,
        );

        $response = $controller(new Request());

        self::assertSame('"Signature did not pass data verification!"', $response->getContent());
        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testTheEventIsDispatched(): void
    {
        $this->eventDispatcher
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(NotificationReceivedEvent::class), NotificationReceivedEvent::NAME);

        $this->notify(['notification_type' => 'unknown']);
    }

    public function testUploadOfANewResourceStoresNothing(): void
    {
        $this->gateway->expects(self::once())->method('invalidateResourceListCache');
        $this->gateway->expects(self::once())->method('invalidateTagsCache');
        $this->gateway->expects(self::once())->method('invalidateFoldersCache');

        $this->notify($this->uploadPayload());

        self::assertSame([], $this->stored);
        self::assertSame([self::ASSET_ID], $this->invalidatedAssetIds());
    }

    public function testOverwriteUpdatesTheStoredResource(): void
    {
        $resource = $this->storeResource(self::ASSET_ID, 'media/sample');

        $this->notify($this->uploadPayload());

        self::assertSame([$resource], $this->stored);
        self::assertSame('https://res.cloudinary.com/demo/image/upload/media/sample', $resource->getUrl());
        self::assertSame('1608120578', $resource->getVersion());
        self::assertSame(380250, $resource->getSize());
        self::assertSame(['new'], $resource->getTags());
        self::assertSame('0b40494da087cba7092d29c58aede2e2', $resource->getMd5());
        self::assertSame('sample', $resource->getName());
    }

    public function testOverwriteSwitchesAResourceStoredBefore40ToTheAssetId(): void
    {
        $resource = $this->storeNotMigratedResource('upload|image|media/sample');

        $this->notify($this->uploadPayload());

        self::assertSame([$resource], $this->stored);
        self::assertSame(self::ASSET_ID, $resource->getRemoteId());
        self::assertSame(['public_id' => 'media/sample', 'type' => 'upload', 'resource_type' => 'image'], $resource->getProviderData());
    }

    public function testDeleteRemovesTheStoredResources(): void
    {
        $first = $this->storeResource('a1', 'sample');
        $notMigrated = $this->storeNotMigratedResource('upload|video|sample3');

        $this->notify([
            'notification_type' => 'delete',
            'resources' => [
                ['resource_type' => 'image', 'type' => 'upload', 'asset_id' => 'a1', 'public_id' => 'sample', 'version' => 1],
                ['resource_type' => 'image', 'type' => 'upload', 'asset_id' => 'a2', 'public_id' => 'sample2', 'version' => 1],
                ['resource_type' => 'video', 'type' => 'upload', 'asset_id' => 'a3', 'public_id' => 'sample3', 'version' => 1],
            ],
        ]);

        self::assertSame([$first, $notMigrated], $this->removed);
        self::assertSame(['a1', 'a2', 'a3'], $this->invalidatedAssetIds());
    }

    public function testMoveInDynamicFolderModeChangesTheFolder(): void
    {
        $resource = $this->storeResource(self::ASSET_ID, 'blue_sweater', Folder::fromPath('clothing'));
        $toRoot = $this->storeResource('a2', 'red_shirt', Folder::fromPath('shirts'));

        $this->notify(
            [
                'notification_type' => 'move',
                'resources' => [
                    'blue_sweater' => [
                        'asset_id' => self::ASSET_ID,
                        'resource_type' => 'image',
                        'type' => 'upload',
                        'from_asset_folder' => 'clothing',
                        'to_asset_folder' => 'clothing_sale',
                        'display_name' => 'Blue sweater',
                    ],
                    'red_shirt' => [
                        'asset_id' => 'a2',
                        'resource_type' => 'image',
                        'type' => 'upload',
                        'from_asset_folder' => 'shirts',
                        'to_asset_folder' => '',
                    ],
                ],
            ],
            CloudinaryProvider::FOLDER_MODE_DYNAMIC,
        );

        self::assertSame([$resource, $toRoot], $this->stored);
        self::assertSame('clothing_sale', $resource->getFolder()?->getPath());
        self::assertSame('Blue sweater', $resource->getName());
        self::assertNull($toRoot->getFolder());
        self::assertSame('red_shirt', $toRoot->getName());
    }

    public function testMoveInFixedFolderModeIsIgnored(): void
    {
        $this->storeResource(self::ASSET_ID, 'blue_sweater', Folder::fromPath('clothing'));

        $this->notify([
            'notification_type' => 'move',
            'resources' => [
                'blue_sweater' => ['asset_id' => self::ASSET_ID, 'resource_type' => 'image', 'type' => 'upload', 'to_asset_folder' => 'sale'],
            ],
        ]);

        self::assertSame([], $this->stored);
    }

    public function testRenameInFixedFolderModeChangesThePublicIdTheFolderAndTheName(): void
    {
        $resource = $this->storeResource(self::ASSET_ID, 'old', Folder::fromPath('media/old'));
        $resource->setLegacyRemoteId('upload|image|media/old/old');

        $this->notify($this->renamePayload('media/old/old', 'media/new/renamed'));

        self::assertSame([$resource], $this->stored);
        self::assertSame(self::ASSET_ID, $resource->getRemoteId());
        self::assertSame('upload|image|media/old/old', $resource->getLegacyRemoteId());
        self::assertSame(['public_id' => 'media/new/renamed', 'type' => 'upload', 'resource_type' => 'image'], $resource->getProviderData());
        self::assertSame('media/new', $resource->getFolder()?->getPath());
        self::assertSame('renamed', $resource->getName());
        self::assertSame('https://res.cloudinary.com/demo/image/upload/media/new/renamed', $resource->getUrl());
        self::assertSame(
            ['upload|image|media/old/old', 'upload|image|media/new/renamed'],
            array_map(static fn (CloudinaryRemoteId $remoteId): string => $remoteId->getLegacyRemoteId(), $this->invalidatedResources),
        );
    }

    public function testRenameInDynamicFolderModeKeepsTheFolderAndTheName(): void
    {
        $resource = $this->storeResource(self::ASSET_ID, 'My image', Folder::fromPath('media'));

        $this->notify($this->renamePayload('old', 'renamed'), CloudinaryProvider::FOLDER_MODE_DYNAMIC);

        self::assertSame([$resource], $this->stored);
        self::assertSame('renamed', $resource->getProviderDataProperty('public_id'));
        self::assertSame('media', $resource->getFolder()?->getPath());
        self::assertSame('My image', $resource->getName());
    }

    public function testRenameSwitchesAResourceStoredBefore40ToTheAssetId(): void
    {
        $resource = $this->storeNotMigratedResource('upload|image|media/old');

        $this->notify($this->renamePayload('media/old', 'media/new'));

        self::assertSame([$resource], $this->stored);
        self::assertSame(self::ASSET_ID, $resource->getRemoteId());
        self::assertSame('upload|image|media/old', $resource->getLegacyRemoteId());
        self::assertSame('media/new', $resource->getProviderDataProperty('public_id'));
    }

    public function testRenameOfAnUnknownResourceStoresNothing(): void
    {
        $this->notify($this->renamePayload('old', 'new'));

        self::assertSame([], $this->stored);
    }

    public function testDisplayNameChangeInDynamicFolderMode(): void
    {
        $resource = $this->storeResource(self::ASSET_ID, 'old name');

        $this->notify(
            [
                'notification_type' => 'resource_display_name_changed',
                'resources' => [
                    'strawberry' => [
                        'previous_display_name' => 'old name',
                        'new_display_name' => 'Strawberry',
                        'asset_id' => self::ASSET_ID,
                        'public_id' => 'strawberry',
                        'resource_type' => 'image',
                        'type' => 'upload',
                    ],
                    'unknown' => ['new_display_name' => 'Unknown', 'asset_id' => 'a2', 'public_id' => 'unknown', 'resource_type' => 'image', 'type' => 'upload'],
                ],
            ],
            CloudinaryProvider::FOLDER_MODE_DYNAMIC,
        );

        self::assertSame([$resource], $this->stored);
        self::assertSame('Strawberry', $resource->getName());
    }

    public function testDisplayNameChangeInFixedFolderModeIsIgnored(): void
    {
        $this->storeResource(self::ASSET_ID, 'old name');

        $this->notify([
            'notification_type' => 'resource_display_name_changed',
            'resources' => [
                'strawberry' => ['new_display_name' => 'Strawberry', 'asset_id' => self::ASSET_ID, 'public_id' => 'strawberry', 'resource_type' => 'image', 'type' => 'upload'],
            ],
        ]);

        self::assertSame([], $this->stored);
    }

    public function testTagsChange(): void
    {
        $resource = $this->storeResource(self::ASSET_ID, 'sample');
        $resource->setTags(['old', 'kept']);

        $this->gateway->expects(self::once())->method('invalidateTagsCache');

        $this->notify([
            'notification_type' => 'resource_tags_changed',
            'resources' => [
                ['asset_id' => self::ASSET_ID, 'public_id' => 'sample', 'resource_type' => 'image', 'type' => 'upload', 'added' => ['new'], 'removed' => ['old']],
                ['asset_id' => 'a2', 'public_id' => 'unknown', 'resource_type' => 'image', 'type' => 'upload', 'added' => ['new']],
            ],
        ]);

        self::assertSame([$resource], $this->stored);
        self::assertSame(['kept', 'new'], $resource->getTags());
    }

    public function testTagsChangeSwitchesAResourceStoredBy3xAfterTheMigration(): void
    {
        // A 3.x pod stored it after the migration: no legacy remote ID, no provider data.
        $resource = $this->notMigratedResources['upload|image|sample'] = new RemoteResource(
            remoteId: 'upload|image|sample',
            type: 'image',
            url: 'https://res.cloudinary.com/demo/image/upload/sample',
            md5: 'old',
            id: 3,
        );

        $this->notify([
            'notification_type' => 'resource_tags_changed',
            'resources' => [
                ['asset_id' => self::ASSET_ID, 'public_id' => 'sample', 'resource_type' => 'image', 'type' => 'upload', 'added' => ['new']],
            ],
        ]);

        self::assertSame([$resource], $this->stored);
        self::assertSame(self::ASSET_ID, $resource->getRemoteId());
        self::assertSame('upload|image|sample', $resource->getLegacyRemoteId());
        self::assertSame(['public_id' => 'sample', 'type' => 'upload', 'resource_type' => 'image'], $resource->getProviderData());
        self::assertSame(['new'], $resource->getTags());
    }

    public function testALegacyRemoteIdOfAnotherResourceIsNotTaken(): void
    {
        // The resource had the public ID "sample" at the migration and was renamed since.
        $renamed = $this->storeResource('a1', 'renamed');
        $renamed->setLegacyRemoteId('upload|image|sample');

        // A 3.x pod stored another asset under the public ID "sample" after the migration.
        $resource = $this->notMigratedResources['upload|image|sample'] = new RemoteResource(
            remoteId: 'upload|image|sample',
            type: 'image',
            url: 'https://res.cloudinary.com/demo/image/upload/sample',
            md5: 'old',
            id: 3,
        );

        $this->notify([
            'notification_type' => 'resource_tags_changed',
            'resources' => [
                ['asset_id' => self::ASSET_ID, 'public_id' => 'sample', 'resource_type' => 'image', 'type' => 'upload', 'added' => ['new']],
            ],
        ]);

        self::assertSame([$resource], $this->stored);
        self::assertSame(self::ASSET_ID, $resource->getRemoteId());
        self::assertNull($resource->getLegacyRemoteId());
        self::assertSame('upload|image|sample', $renamed->getLegacyRemoteId());
    }

    public function testFolderMoveOrRenameUpdatesTheFoldersInDynamicFolderMode(): void
    {
        $inFolder = $this->storeResource('a1', 'one', Folder::fromPath('folder1/my_folder'));
        $inSubfolder = $this->storeResource('a2', 'two', Folder::fromPath('folder1/my_folder/sub'));
        // Matched by LIKE, "_" is a wildcard there.
        $similar = $this->storeResource('a3', 'three', Folder::fromPath('folder1/myXfolder/sub'));

        $this->repository
            ->expects(self::once())
            ->method('matching')
            ->willReturn($this->lazyCollection([$inFolder, $inSubfolder, $similar]));

        $this->gateway->expects(self::once())->method('invalidateFoldersCache');

        $this->notify(
            [
                'notification_type' => 'move_or_rename_asset_folder',
                'from_path' => 'folder1/my_folder',
                'to_path' => 'folder2/my_folder',
                'status' => 'success',
            ],
            CloudinaryProvider::FOLDER_MODE_DYNAMIC,
        );

        self::assertSame([$inFolder, $inSubfolder], $this->stored);
        self::assertSame('folder2/my_folder', $inFolder->getFolder()?->getPath());
        self::assertSame('folder2/my_folder/sub', $inSubfolder->getFolder()?->getPath());
        self::assertSame('folder1/myXfolder/sub', $similar->getFolder()?->getPath());
    }

    public function testFolderMoveOrRenameInFixedFolderModeOnlyInvalidatesTheFolderCache(): void
    {
        $this->repository->expects(self::never())->method('matching');
        $this->gateway->expects(self::once())->method('invalidateFoldersCache');

        $this->notify(['notification_type' => 'move_or_rename_asset_folder', 'from_path' => 'a/b', 'to_path' => 'a/c', 'status' => 'success']);

        self::assertSame([], $this->stored);
    }

    public function testContextChange(): void
    {
        $resource = $this->storeResource(self::ASSET_ID, 'fruit');
        $resource->setAltText('Old alt')->setCaption('Caption')->setContext(['source' => 'old', 'gone' => 'x']);

        $this->notify([
            'notification_type' => 'resource_context_changed',
            'resources' => [
                'media/fruit' => [
                    'asset_id' => self::ASSET_ID,
                    'resource_type' => 'image',
                    'type' => 'upload',
                    'added' => [['name' => 'original_filename', 'value' => null]],
                    'updated' => [['name' => 'alt', 'value' => 'New alt'], ['name' => 'source', 'value' => 'new']],
                    'removed' => [['name' => 'caption', 'value' => 'Caption'], ['name' => 'gone', 'value' => 'x']],
                ],
            ],
        ]);

        self::assertSame([$resource], $this->stored);
        self::assertSame('New alt', $resource->getAltText());
        self::assertNull($resource->getCaption());
        self::assertSame('fruit', $resource->getOriginalFilename());
        self::assertSame(['source' => 'new'], $resource->getContext());
    }

    #[DataProvider('folderNotificationProvider')]
    public function testFolderNotificationsInvalidateTheFolderCache(array $payload): void
    {
        $this->gateway->expects(self::once())->method('invalidateFoldersCache');
        $this->provider->expects(self::never())->method('store');

        $this->notify($payload);
    }

    public static function folderNotificationProvider(): iterable
    {
        yield 'create' => [['notification_type' => 'create_folder', 'folder_path' => 'a/b', 'folder_name' => 'b']];

        yield 'delete' => [['notification_type' => 'delete_folder', 'folder_path' => 'a/b', 'folder_name' => 'b']];

        yield 'move or rename' => [['notification_type' => 'move_or_rename_asset_folder', 'from_path' => 'a/b', 'to_path' => 'a/c', 'status' => 'success']];
    }

    private function notify(array $payload, string $folderMode = CloudinaryProvider::FOLDER_MODE_FIXED): JsonResponse
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->with(RemoteResource::class)->willReturn($this->repository);
        $entityManager->expects(self::never())->method('createQueryBuilder');

        $controller = new NotifyController(
            $this->gateway,
            $this->provider,
            $this->signatureVerifier,
            $entityManager,
            $this->eventDispatcher,
            $folderMode,
        );

        $request = new Request([], [], [], [], [], [], (string) json_encode($payload));
        $response = $controller($request);

        self::assertSame('"Notification handled."', $response->getContent());
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());

        return $response;
    }

    /**
     * @param RemoteResource[] $resources
     */
    private function lazyCollection(array $resources): AbstractLazyCollection&Selectable
    {
        return new class($resources) extends AbstractLazyCollection implements Selectable {
            public function __construct(private readonly array $resources) {}

            public function matching(Criteria $criteria): Collection
            {
                return $this->collection->matching($criteria);
            }

            protected function doInitialize(): void
            {
                $this->collection = new ArrayCollection($this->resources);
            }
        };
    }

    private function storeResource(string $assetId, string $name, ?Folder $folder = null): RemoteResource
    {
        return $this->resources[$assetId] = new RemoteResource(
            remoteId: $assetId,
            type: 'image',
            url: 'https://res.cloudinary.com/demo/image/upload/old',
            md5: 'old',
            id: 1,
            name: $name,
            folder: $folder,
            providerData: ['public_id' => $name, 'type' => 'upload', 'resource_type' => 'image'],
        );
    }

    private function storeNotMigratedResource(string $legacyRemoteId): RemoteResource
    {
        $parts = CloudinaryRemoteId::fromRemoteId($legacyRemoteId);

        $resource = new RemoteResource(
            remoteId: $legacyRemoteId,
            type: 'image',
            url: 'https://res.cloudinary.com/demo/image/upload/old',
            md5: 'old',
            id: 2,
            name: 'old',
            providerData: $parts->getProviderData(),
        );

        $resource->setLegacyRemoteId($legacyRemoteId);

        return $this->notMigratedResources[$legacyRemoteId] = $resource;
    }

    private function uploadPayload(): array
    {
        return [
            'notification_type' => 'upload',
            'timestamp' => '2020-12-16T12:09:39+00:00',
            'request_id' => '71763d4cacf19521f5691a02c8b143b1',
            'asset_id' => self::ASSET_ID,
            'public_id' => 'media/sample',
            'version' => 1608120578,
            'version_id' => '3144395a27aa6c02df1ca8aaf9aa6e7a',
            'width' => 1279,
            'height' => 853,
            'format' => 'jpg',
            'resource_type' => 'image',
            'created_at' => '2020-12-16T12:09:38Z',
            'tags' => ['new'],
            'bytes' => 380250,
            'type' => 'upload',
            'etag' => '0b40494da087cba7092d29c58aede2e2',
            'placeholder' => false,
            'url' => 'http://res.cloudinary.com/demo/image/upload/v1608120578/media/sample.jpg',
            'secure_url' => 'https://res.cloudinary.com/demo/image/upload/v1608120578/media/sample.jpg',
            'original_filename' => 'jeans-1421398-1279x852',
        ];
    }

    private function renamePayload(string $fromPublicId, string $toPublicId): array
    {
        return [
            'notification_type' => 'rename',
            'timestamp' => '2023-05-31T10:00:00+00:00',
            'request_id' => 'c4b0b9a6f5a9d9a5a3e6b1c3f2e9d8a7',
            'resource_type' => 'image',
            'type' => 'upload',
            'asset_id' => self::ASSET_ID,
            'from_public_id' => $fromPublicId,
            'to_public_id' => $toPublicId,
        ];
    }

    /**
     * @return string[]
     */
    private function invalidatedAssetIds(): array
    {
        return array_map(static fn (CloudinaryRemoteId $remoteId): ?string => $remoteId->getAssetId(), $this->invalidatedResources);
    }
}
