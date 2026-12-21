<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Tests\Core\Provider\Cloudinary;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Netgen\RemoteMedia\API\Values\Folder;
use Netgen\RemoteMedia\API\Values\RemoteResource;
use Netgen\RemoteMedia\API\Values\RemoteResourceLocation;
use Netgen\RemoteMedia\Core\AbstractProvider;
use Netgen\RemoteMedia\Core\Factory\DateTime as DateTimeFactory;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\CloudinaryProvider;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\CloudinaryRemoteId;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\Converter\VisibilityType as VisibilityTypeConverter;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\GatewayInterface;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\Resolver\UploadOptions as UploadOptionsResolver;
use Netgen\RemoteMedia\Core\Resolver\Variation as VariationResolver;
use Netgen\RemoteMedia\Core\Transformation\Registry;
use Netgen\RemoteMedia\Exception\RemoteResourceNotFoundException;
use Netgen\RemoteMedia\Tests\AbstractTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;

use function restore_error_handler;
use function set_error_handler;

use const E_USER_DEPRECATED;

/**
 * The remote ID is the asset ID. Resources stored before 4.0 keep their legacy remote ID (`type|resource_type|public_id`).
 */
#[CoversClass(CloudinaryProvider::class)]
#[CoversClass(AbstractProvider::class)]
final class CloudinaryProviderRemoteIdTest extends AbstractTestCase
{
    private GatewayInterface&MockObject $gateway;

    private EntityManagerInterface&MockObject $entityManager;

    private EntityRepository&MockObject $resourceRepository;

    /**
     * Stored resources, found by the repository by any criteria.
     *
     * @var RemoteResource[]
     */
    private array $storedResources = [];

    /** @var string[] */
    private array $deprecations = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->gateway = $this->createMock(GatewayInterface::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->resourceRepository = $this->createMock(EntityRepository::class);

        $this->entityManager
            ->method('getRepository')
            ->willReturnMap([
                [RemoteResource::class, $this->resourceRepository],
                [RemoteResourceLocation::class, $this->createMock(EntityRepository::class)],
            ]);

        $this->resourceRepository
            ->method('findOneBy')
            ->willReturnCallback(function (array $criteria): ?RemoteResource {
                foreach ($this->storedResources as $resource) {
                    if (
                        (isset($criteria['remoteId']) && $resource->getRemoteId() === $criteria['remoteId'])
                        || (isset($criteria['legacyRemoteId']) && $resource->getLegacyRemoteId() === $criteria['legacyRemoteId'])
                    ) {
                        return $resource;
                    }
                }

                return null;
            });

        set_error_handler(function (int $level, string $message): bool {
            $this->deprecations[] = $message;

            return true;
        }, E_USER_DEPRECATED);
    }

    #[\Override]
    protected function tearDown(): void
    {
        restore_error_handler();
    }

    public function testLoadFromRemoteByAssetId(): void
    {
        $resource = $this->createResource('a1b2', 'media/sample');

        $this->gateway
            ->expects(self::once())
            ->method('getByAssetId')
            ->with('a1b2')
            ->willReturn($resource);

        $this->gateway->expects(self::never())->method('get');

        self::assertSame($resource, $this->createProvider()->loadFromRemote('a1b2'));
        self::assertSame([], $this->deprecations);
    }

    public function testLoadFromRemoteByLegacyRemoteIdIsDeprecated(): void
    {
        $resource = $this->createResource('a1b2', 'media/sample');

        $this->gateway
            ->expects(self::once())
            ->method('get')
            ->with(CloudinaryRemoteId::fromRemoteId('upload|image|media/sample'))
            ->willReturn($resource);

        $loaded = $this->createProvider()->loadFromRemote('upload|image|media/sample');

        self::assertSame('a1b2', $loaded->getRemoteId());
        self::assertSame('upload|image|media/sample', $loaded->getLegacyRemoteId());
        self::assertSame(
            ['Since netgen/remote-media-bundle 4.0: Loading the remote resource by the legacy remote ID "upload|image|media/sample" is deprecated and won\'t be supported in 5.0. Use its remote ID "a1b2" instead.'],
            $this->deprecations,
        );
    }

    public function testLoadByRemoteId(): void
    {
        $resource = $this->storeResource('a1b2', 'media/sample');

        self::assertSame($resource, $this->createProvider()->loadByRemoteId('a1b2'));
        self::assertSame([], $this->deprecations);
    }

    public function testLoadByLegacyRemoteIdFindsTheResourceAfterARename(): void
    {
        $resource = $this->storeResource('a1b2', 'media/renamed');
        $resource->setLegacyRemoteId('upload|image|media/sample');

        self::assertSame($resource, $this->createProvider()->loadByRemoteId('upload|image|media/sample'));
        self::assertCount(1, $this->deprecations);
    }

    public function testLoadByLegacyRemoteIdFindsAResourceWhichIsNotSwitchedYet(): void
    {
        // Stored by 3.x after the migration, or not found on the remote by the backfill.
        $resource = $this->storeResource('upload|image|media/sample', 'media/sample');

        self::assertSame($resource, $this->createProvider()->loadByRemoteId('upload|image|media/sample'));
        self::assertCount(1, $this->deprecations);
    }

    public function testLoadByLegacyRemoteIdDoesNotUseTheCurrentPublicId(): void
    {
        $this->storeResource('a1b2', 'media/sample');

        self::expectException(RemoteResourceNotFoundException::class);

        $this->createProvider()->loadByRemoteId('upload|image|media/sample');
    }

    public function testStoreSwitchesAResourceStoredBefore40ToTheAssetId(): void
    {
        $notMigrated = $this->storeResource('upload|image|media/sample', 'media/sample', 7);
        $notMigrated->setLegacyRemoteId('upload|image|media/sample');

        $fromRemote = $this->createResource('a1b2', 'media/sample');
        $fromRemote->setSize(123);

        $this->entityManager->expects(self::once())->method('persist')->with($notMigrated);

        $stored = $this->createProvider()->store($fromRemote);

        self::assertSame($notMigrated, $stored);
        self::assertSame('a1b2', $stored->getRemoteId());
        self::assertSame('upload|image|media/sample', $stored->getLegacyRemoteId());
        self::assertSame(123, $stored->getSize());
    }

    public function testStoreDoesNotTakeALegacyRemoteIdOfAnotherResource(): void
    {
        $other = $this->storeResource('c3d4', 'media/renamed', 7);
        $other->setLegacyRemoteId('upload|image|media/sample');

        $fromRemote = $this->createResource('a1b2', 'media/sample');
        $fromRemote->setLegacyRemoteId('upload|image|media/sample');

        $this->entityManager->expects(self::once())->method('persist')->with($fromRemote);

        $this->createProvider()->store($fromRemote);

        self::assertNull($fromRemote->getLegacyRemoteId());
        self::assertSame('upload|image|media/sample', $other->getLegacyRemoteId());
    }

    public function testNamedRemoteResourceWithLegacyRemoteIdIsStoredOnceWithTheLegacyRemoteId(): void
    {
        $stored = $this->storeResource('a1b2', 'media/sample', 7);

        $this->gateway
            ->expects(self::once())
            ->method('get')
            ->willReturn($this->createResource('a1b2', 'media/sample'));

        $provider = $this->createProvider(['logo' => 'upload|image|media/sample']);

        self::assertSame($stored, $provider->loadNamedRemoteResource('logo'));
        self::assertSame('upload|image|media/sample', $stored->getLegacyRemoteId());

        // The next time it's found in the database.
        self::assertSame($stored, $provider->loadNamedRemoteResource('logo'));
    }

    public function testUpdateOnRemoteUpdatesStaleProviderData(): void
    {
        $resource = $this->createResource('a1b2', 'media/old/sample', 7);
        $resource->setFolder(Folder::fromPath('media/old'))->setTags(['a']);

        $current = new CloudinaryRemoteId('upload', 'image', 'media/new/sample', CloudinaryProvider::FOLDER_MODE_FIXED, 'a1b2');

        $this->gateway
            ->expects(self::once())
            ->method('resolve')
            ->with(CloudinaryRemoteId::fromResource($resource))
            ->willReturn($current);

        $this->gateway
            ->expects(self::once())
            ->method('update')
            ->with($current, self::callback(static fn (array $options): bool => $options['tags'] === ['a']));

        $this->gateway
            ->method('getDownloadLink')
            ->with($current)
            ->willReturn('https://res.cloudinary.com/demo/image/upload/media/new/sample');

        $this->createProvider()->updateOnRemote($resource);

        self::assertSame('media/new/sample', $resource->getProviderDataProperty('public_id'));
        self::assertSame('media/new', $resource->getFolder()?->getPath());
        self::assertSame('https://res.cloudinary.com/demo/image/upload/media/new/sample', $resource->getUrl());
        self::assertSame('sample', $resource->getName());
    }

    public function testUpdateOnRemoteInDynamicFolderModeKeepsTheNameAndFolderOfARenamedResource(): void
    {
        $resource = $this->createResource('a1b2', 'old-public-id', 7);
        $resource->setFolder(Folder::fromPath('media'))->setName('Display name');

        $current = new CloudinaryRemoteId('upload', 'image', 'new-public-id', CloudinaryProvider::FOLDER_MODE_DYNAMIC, 'a1b2');

        $this->gateway->method('resolve')->willReturn($current);
        $this->gateway->method('getDownloadLink')->willReturn('https://res.cloudinary.com/demo/image/upload/new-public-id');

        $this->createProvider([], CloudinaryProvider::FOLDER_MODE_DYNAMIC)->updateOnRemote($resource);

        self::assertSame('new-public-id', $resource->getProviderDataProperty('public_id'));
        self::assertSame('https://res.cloudinary.com/demo/image/upload/new-public-id', $resource->getUrl());
        self::assertSame('Display name', $resource->getName());
        self::assertSame('media', $resource->getFolder()?->getPath());
    }

    public function testUpdateOnRemoteKeepsTheUrlIfThePublicIdDidNotChange(): void
    {
        $resource = $this->createResource('a1b2', 'media/sample', 7);

        $this->gateway->method('resolve')->willReturnArgument(0);
        $this->gateway->expects(self::never())->method('getDownloadLink');

        $this->createProvider()->updateOnRemote($resource);

        self::assertSame('https://res.cloudinary.com/demo/image/upload/media/sample', $resource->getUrl());
    }

    public function testUpdateOnRemoteOfAResourceGoneFromTheRemote(): void
    {
        $resource = $this->createResource('a1b2', 'media/sample');

        $this->gateway
            ->method('resolve')
            ->willThrowException(new RemoteResourceNotFoundException('a1b2'));

        $this->gateway->expects(self::never())->method('update');

        self::expectException(RemoteResourceNotFoundException::class);

        $this->createProvider()->updateOnRemote($resource);
    }

    public function testMoveOnRemoteInFixedFolderModeRenamesAndReloadsByAssetId(): void
    {
        $resource = $this->createResource('a1b2', 'media/sample', 7);
        $resource->setFolder(Folder::fromPath('media'));

        $this->gateway->method('resolve')->willReturnArgument(0);

        $this->gateway
            ->expects(self::once())
            ->method('rename')
            ->with(
                new CloudinaryRemoteId('upload', 'image', 'media/sample', CloudinaryProvider::FOLDER_MODE_FIXED, 'a1b2'),
                new CloudinaryRemoteId('upload', 'image', 'archive/sample', CloudinaryProvider::FOLDER_MODE_FIXED, 'a1b2'),
            );

        $moved = $this->createResource('a1b2', 'archive/sample');
        $moved->setFolder(Folder::fromPath('archive'));

        $this->gateway
            ->expects(self::once())
            ->method('getByAssetId')
            ->with('a1b2')
            ->willReturn($moved);

        $returned = $this->createProvider()->moveOnRemote($resource, Folder::fromPath('archive'));

        self::assertSame(7, $returned->getId());
        self::assertSame('a1b2', $returned->getRemoteId());
        self::assertSame('archive/sample', $returned->getProviderDataProperty('public_id'));
        self::assertSame('archive', $returned->getFolder()?->getPath());
    }

    public function testMoveOnRemoteInDynamicFolderModeReloadsByAssetId(): void
    {
        $resource = $this->createResource('a1b2', 'sample', 7);

        $this->gateway->method('resolve')->willReturnArgument(0);

        $this->gateway
            ->expects(self::once())
            ->method('update')
            ->with(
                new CloudinaryRemoteId('upload', 'image', 'sample', CloudinaryProvider::FOLDER_MODE_DYNAMIC, 'a1b2'),
                ['asset_folder' => 'archive'],
            );

        $this->gateway
            ->expects(self::once())
            ->method('getByAssetId')
            ->with('a1b2')
            ->willReturn($this->createResource('a1b2', 'sample'));

        $this->createProvider([], CloudinaryProvider::FOLDER_MODE_DYNAMIC)->moveOnRemote($resource, Folder::fromPath('archive'));
    }

    public function testMoveOnRemoteSwitchesAResourceStoredBefore40ToTheAssetId(): void
    {
        $resource = new RemoteResource(
            remoteId: 'upload|image|sample',
            type: 'image',
            url: 'https://example.com/sample.jpg',
            md5: 'md5',
            id: 7,
            providerData: ['public_id' => 'sample', 'type' => 'upload', 'resource_type' => 'image'],
        );

        $this->gateway->method('resolve')->willReturnArgument(0);

        $this->gateway
            ->expects(self::once())
            ->method('get')
            ->with(CloudinaryRemoteId::fromRemoteId('upload|image|sample', CloudinaryProvider::FOLDER_MODE_DYNAMIC))
            ->willReturn($this->createResource('a1b2', 'sample'));

        $returned = $this->createProvider([], CloudinaryProvider::FOLDER_MODE_DYNAMIC)->moveOnRemote($resource, null);

        self::assertSame('a1b2', $returned->getRemoteId());
    }

    public function testDeleteFromRemoteUsesTheAssetId(): void
    {
        $this->gateway
            ->expects(self::once())
            ->method('delete')
            ->with(self::callback(static fn (CloudinaryRemoteId $remoteId): bool => $remoteId->getAssetId() === 'a1b2'));

        $this->createProvider()->deleteFromRemote($this->createResource('a1b2', 'media/sample'));
    }

    public function testDeliveryUsesThePublicIdOfTheProviderData(): void
    {
        $this->gateway
            ->expects(self::once())
            ->method('getDownloadLink')
            ->with(new CloudinaryRemoteId('private', 'raw', 'docs/file.pdf', CloudinaryProvider::FOLDER_MODE_FIXED, 'a1b2'))
            ->willReturn('https://res.cloudinary.com/demo/raw/private/docs/file.pdf');

        $resource = new RemoteResource(
            remoteId: 'a1b2',
            type: 'document',
            url: 'https://example.com',
            md5: 'md5',
            providerData: ['public_id' => 'docs/file.pdf', 'type' => 'private', 'resource_type' => 'raw'],
        );

        self::assertSame('https://res.cloudinary.com/demo/raw/private/docs/file.pdf', $this->createProvider()->generateDownloadLink($resource));
    }

    private function createProvider(array $namedRemoteResources = [], string $folderMode = CloudinaryProvider::FOLDER_MODE_FIXED): CloudinaryProvider
    {
        return new CloudinaryProvider(
            new Registry(),
            new VariationResolver(new Registry(), new NullLogger()),
            $this->entityManager,
            $this->gateway,
            new DateTimeFactory(),
            new UploadOptionsResolver(new VisibilityTypeConverter(), $folderMode, true, false),
            $namedRemoteResources,
            [],
            $folderMode,
            new NullLogger(),
        );
    }

    private function createResource(string $remoteId, string $publicId, ?int $id = null): RemoteResource
    {
        return new RemoteResource(
            remoteId: $remoteId,
            type: 'image',
            url: 'https://res.cloudinary.com/demo/image/upload/' . $publicId,
            md5: 'md5',
            id: $id,
            providerData: ['public_id' => $publicId, 'type' => 'upload', 'resource_type' => 'image'],
        );
    }

    private function storeResource(string $remoteId, string $publicId, ?int $id = 1): RemoteResource
    {
        return $this->storedResources[] = $this->createResource($remoteId, $publicId, $id);
    }
}
