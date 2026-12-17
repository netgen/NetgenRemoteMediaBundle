<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Tests\Core\Provider\Cloudinary\Factory;

use Netgen\RemoteMedia\API\Factory\FileHash as FileHashFactoryInterface;
use Netgen\RemoteMedia\API\Values\Folder;
use Netgen\RemoteMedia\API\Values\RemoteResource;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\CloudinaryProvider;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\Converter\ResourceType as ResourceTypeConverter;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\Converter\VisibilityType as VisibilityTypeConverter;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\Factory\CloudinaryConfiguration;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\Factory\RemoteResource as RemoteResourceFactory;
use Netgen\RemoteMedia\Exception\Factory\InvalidDataException;
use Netgen\RemoteMedia\Tests\AbstractTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

#[CoversClass(RemoteResourceFactory::class)]
final class RemoteResourceTest extends AbstractTestCase
{
    private RemoteResourceFactory $fixedFolderModeRemoteResourceFactory;

    private RemoteResourceFactory $dynamicFolderModeRemoteResourceFactory;

    private MockObject $fileHashFactoryMock;

    #[\Override]
    protected function setUp(): void
    {
        $this->fileHashFactoryMock = $this->createMock(FileHashFactoryInterface::class);

        $cloudinaryConfigurationFactory = new CloudinaryConfiguration(
            'testcloud',
            'apikey',
            'apisecret',
            'https://api.cloudinary.com',
            false,
        );

        $cloudinaryConfigurationFactory->create();

        $this->fixedFolderModeRemoteResourceFactory = new RemoteResourceFactory(
            new ResourceTypeConverter(),
            new VisibilityTypeConverter(),
            $this->fileHashFactoryMock,
            CloudinaryProvider::FOLDER_MODE_FIXED,
        );

        $this->dynamicFolderModeRemoteResourceFactory = new RemoteResourceFactory(
            new ResourceTypeConverter(),
            new VisibilityTypeConverter(),
            $this->fileHashFactoryMock,
            CloudinaryProvider::FOLDER_MODE_DYNAMIC,
        );
    }

    #[DataProvider('createDataProvider')]
    public function testCreate(array $cloudinaryResponse, RemoteResource $expectedResource, string $folderMode = CloudinaryProvider::FOLDER_MODE_FIXED): void
    {
        if (!($cloudinaryResponse['etag'] ?? null)) {
            $this->fileHashFactoryMock
                ->expects(self::once())
                ->method('createHash')
                ->with($cloudinaryResponse['secure_url'] ?? $cloudinaryResponse['url'])
                ->willReturn('a522f23sf81aa0afd03387c37e2b6eax');
        }

        $resource = $folderMode === CloudinaryProvider::FOLDER_MODE_FIXED
            ? $this->fixedFolderModeRemoteResourceFactory->create($cloudinaryResponse)
            : $this->dynamicFolderModeRemoteResourceFactory->create($cloudinaryResponse);

        self::assertRemoteResourceSame(
            $expectedResource,
            $resource,
        );
    }

    public function testCreateMissingAssetId(): void
    {
        self::expectException(InvalidDataException::class);
        self::expectExceptionMessage('Missing required "asset_id" property!');

        $this->fixedFolderModeRemoteResourceFactory->create(['public_id' => 'test', 'secure_url' => 'https://example.com/test.jpg']);
    }

    public function testCreateMissingPublicId(): void
    {
        self::expectException(InvalidDataException::class);
        self::expectExceptionMessage('Missing required "public_id" property!');

        $this->fixedFolderModeRemoteResourceFactory->create(['asset_id' => 'abc']);
    }

    public function testCreateMissingUrls(): void
    {
        self::expectException(InvalidDataException::class);
        self::expectExceptionMessage('Missing required "secure_url" or "url" property!');

        $this->dynamicFolderModeRemoteResourceFactory->create(['asset_id' => 'abc', 'public_id' => 'test']);
    }

    public static function createDataProvider(): iterable
    {
        yield [
            [
                'asset_id' => 'a0000000000000000000000000000001',
                'public_id' => 'c87hg9xfxrd4itiim3t0',
                'version' => 1371995958,
                'signature' => 'f8645b000be7d717599affc89a068157e4748276',
                'width' => 864,
                'height' => 576,
                'format' => 'jpg',
                'resource_type' => 'image',
                'created_at' => '2013-06-23T13:59:18Z',
                'bytes' => 120253,
                'type' => 'upload',
                'url' => 'http://res.cloudinary.com/testcloud/image/upload/v1371995958/c87hg9xfxrd4itiim3t0.jpg',
                'secure_url' => 'https://res.cloudinary.com/testcloud/image/upload/v1371995958/c87hg9xfxrd4itiim3t0.jpg',
                'etag' => 'e522f43cf89aa0afd03387c37e2b6e12',
                'tags' => ['tag1'],
                'overwritten' => 'true',
                'context' => [
                    'custom' => [
                        'alt' => 'alt text',
                        'alt_text' => 'alt text',
                        'caption' => 'caption text',
                        'type' => 'product_image',
                        'source' => 'user_upload',
                    ],
                ],
                'variations' => [
                    'variation1',
                    'variation2',
                ],
            ],
            new RemoteResource(
                remoteId: 'a0000000000000000000000000000001',
                providerData: ['public_id' => 'c87hg9xfxrd4itiim3t0', 'type' => 'upload', 'resource_type' => 'image'],
                type: 'image',
                url: 'https://res.cloudinary.com/testcloud/image/upload/c87hg9xfxrd4itiim3t0',
                md5: 'e522f43cf89aa0afd03387c37e2b6e12',
                name: 'c87hg9xfxrd4itiim3t0',
                originalFilename: 'c87hg9xfxrd4itiim3t0.jpg',
                version: '1371995958',
                size: 120253,
                altText: 'alt text',
                caption: 'caption text',
                tags: ['tag1'],
                metadata: [
                    'width' => 864,
                    'height' => 576,
                    'format' => 'jpg',
                    'created_at' => '2013-06-23T13:59:18Z',
                ],
                context: [
                    'type' => 'product_image',
                    'source' => 'user_upload',
                ],
            ),
            CloudinaryProvider::FOLDER_MODE_FIXED,
        ];

        yield 'alt text from the API, as written by updateOnRemote()' => [
            [
                'asset_id' => 'a0000000000000000000000000000002',
                'public_id' => 'c87hg9xfxrd4itiim3t0',
                'version' => 1371995958,
                'format' => 'jpg',
                'resource_type' => 'image',
                'bytes' => 120253,
                'type' => 'upload',
                'secure_url' => 'https://res.cloudinary.com/testcloud/image/upload/v1371995958/c87hg9xfxrd4itiim3t0.jpg',
                'etag' => 'e522f43cf89aa0afd03387c37e2b6e12',
                'context' => [
                    'custom' => [
                        'alt' => 'alt text',
                        'caption' => 'caption text',
                    ],
                ],
            ],
            new RemoteResource(
                remoteId: 'a0000000000000000000000000000002',
                providerData: ['public_id' => 'c87hg9xfxrd4itiim3t0', 'type' => 'upload', 'resource_type' => 'image'],
                type: 'image',
                url: 'https://res.cloudinary.com/testcloud/image/upload/c87hg9xfxrd4itiim3t0',
                md5: 'e522f43cf89aa0afd03387c37e2b6e12',
                name: 'c87hg9xfxrd4itiim3t0',
                originalFilename: 'c87hg9xfxrd4itiim3t0.jpg',
                version: '1371995958',
                size: 120253,
                altText: 'alt text',
                caption: 'caption text',
                metadata: [
                    'format' => 'jpg',
                ],
            ),
            CloudinaryProvider::FOLDER_MODE_FIXED,
        ];

        yield [
            [
                'asset_id' => 'a0000000000000000000000000000003',
                'public_id' => 'other/c87hg9xfxrd4itiim3t0',
                'display_name' => 'c87hg9affrd4tthg12a2',
                'signature' => 'f8645b000be7d717599affc89a068157e4748276',
                'format' => 'pdf',
                'resource_type' => 'image',
                'created_at' => '2013-06-23T13:59:18Z',
                'bytes' => 120253,
                'type' => 'upload',
                'url' => 'http://res.cloudinary.com/testcloud/image/upload/v1371995958/other/c87hg9xfxrd4itiim3t0',
                'secure_url' => 'https://res.cloudinary.com/testcloud/image/upload/v1371995958/other/c87hg9xfxrd4itiim3t0',
                'etag' => 'e522f43cf89aa0afd03387c37e2b6e29',
                'context' => [
                    'custom' => [
                        'original_filename' => 'my_original_image.jpg',
                    ],
                ],
            ],
            new RemoteResource(
                remoteId: 'a0000000000000000000000000000003',
                providerData: ['public_id' => 'other/c87hg9xfxrd4itiim3t0', 'type' => 'upload', 'resource_type' => 'image'],
                type: 'document',
                url: 'https://res.cloudinary.com/testcloud/image/upload/other/c87hg9xfxrd4itiim3t0',
                md5: 'e522f43cf89aa0afd03387c37e2b6e29',
                name: 'c87hg9xfxrd4itiim3t0',
                originalFilename: 'my_original_image.jpg',
                visibility: 'public',
                folder: Folder::fromPath('other'),
                size: 120253,
                tags: [],
                metadata: [
                    'format' => 'pdf',
                    'created_at' => '2013-06-23T13:59:18Z',
                ],
            ),
            CloudinaryProvider::FOLDER_MODE_FIXED,
        ];

        yield [
            [
                'asset_id' => 'a0000000000000000000000000000004',
                'public_id' => 'c87hg9xfxrd4itiim3t0',
                'display_name' => 'my_video.mp4',
                'version' => 13711295958,
                'signature' => 'f8645b000be7d717599affc89a068157e4748276',
                'width' => 864,
                'height' => 576,
                'format' => 'mp4',
                'resource_type' => 'video',
                'created_at' => '2013-06-23T13:59:18Z',
                'bytes' => 120253,
                'url' => 'http://res.cloudinary.com/testcloud/video/upload/v1371995958/c87hg9xfxrd4itiim3t0.mp4',
                'secure_url' => 'http://res.cloudinary.com/testcloud/video/upload/v1371995958/c87hg9xfxrd4itiim3t0.mp4',
                'tags' => ['tag1', 'tag2'],
                'overwritten' => 'false',
                'context' => [
                    'alt' => 'alt text',
                    'alt_text' => 'alt text',
                    'caption' => 'caption text',
                ],
                'variations' => [
                    'variation1',
                    'variation2',
                ],
            ],
            new RemoteResource(
                remoteId: 'a0000000000000000000000000000004',
                providerData: ['public_id' => 'c87hg9xfxrd4itiim3t0', 'type' => 'upload', 'resource_type' => 'video'],
                type: 'video',
                url: 'https://res.cloudinary.com/testcloud/video/upload/c87hg9xfxrd4itiim3t0',
                md5: 'a522f23sf81aa0afd03387c37e2b6eax',
                name: 'my_video.mp4',
                originalFilename: 'c87hg9xfxrd4itiim3t0.mp4',
                version: '13711295958',
                size: 120253,
                altText: 'alt text',
                caption: 'caption text',
                tags: ['tag1', 'tag2'],
                metadata: [
                    'width' => 864,
                    'height' => 576,
                    'format' => 'mp4',
                    'created_at' => '2013-06-23T13:59:18Z',
                ],
            ),
            CloudinaryProvider::FOLDER_MODE_DYNAMIC,
        ];

        yield [
            [
                'asset_id' => 'a0000000000000000000000000000005',
                'public_id' => 'c87hg9xfxrd4itiim3t0',
                'version' => 1371995958,
                'signature' => 'f8645b000be7d717599affc89a068157e4748276',
                'width' => 864,
                'height' => 576,
                'format' => 'mp4',
                'resource_type' => 'video',
                'created_at' => '2013-06-23T13:59:18Z',
                'bytes' => 120253,
                'type' => 'authenticated',
                'url' => 'http://res.cloudinary.com/testcloud/video/authenticated/v1371995958/c87hg9xfxrd4itiim3t0.mp4',
                'secure_url' => 'https://res.cloudinary.com/testcloud/video/authenticated/v1371995958/c87hg9xfxrd4itiim3t0.mp4',
                'tags' => ['tag1', 'tag2'],
                'overwritten' => 'false',
                'context' => [],
                'variations' => [
                    'variation1',
                    'variation2',
                ],
                'asset_folder' => 'media/test',
            ],
            new RemoteResource(
                remoteId: 'a0000000000000000000000000000005',
                providerData: ['public_id' => 'c87hg9xfxrd4itiim3t0', 'type' => 'authenticated', 'resource_type' => 'video'],
                type: 'video',
                url: 'https://res.cloudinary.com/testcloud/video/authenticated/c87hg9xfxrd4itiim3t0',
                md5: 'a522f23sf81aa0afd03387c37e2b6eax',
                name: 'c87hg9xfxrd4itiim3t0',
                originalFilename: 'c87hg9xfxrd4itiim3t0.mp4',
                version: '1371995958',
                visibility: 'protected',
                folder: Folder::fromPath('media/test'),
                size: 120253,
                tags: ['tag1', 'tag2'],
                metadata: [
                    'width' => 864,
                    'height' => 576,
                    'format' => 'mp4',
                    'created_at' => '2013-06-23T13:59:18Z',
                ],
            ),
            CloudinaryProvider::FOLDER_MODE_DYNAMIC,
        ];

        yield [
            [
                'asset_id' => 'a0000000000000000000000000000006',
                'public_id' => 'c87hg9xfxrd4itiim3t0',
                'version' => 1371995958,
                'signature' => 'f8645b000be7d717599affc89a068157e4748276',
                'format' => 'mp3',
                'resource_type' => 'video',
                'created_at' => '2013-06-23T13:59:18Z',
                'bytes' => 12025,
                'type' => 'authenticated',
                'secure_url' => 'https://res.cloudinary.com/testcloud/authenticated/video/v1371995958/c87hg9xfxrd4itiim3t0.mp3',
                'etag' => 'e522f43cf89aa0afd03387c37e2b6e29',
                'overwritten' => 'false',
                'context' => [
                    'test' => 'test',
                ],
                'variations' => [
                    'variation1',
                    'variation2',
                ],
            ],
            new RemoteResource(
                remoteId: 'a0000000000000000000000000000006',
                providerData: ['public_id' => 'c87hg9xfxrd4itiim3t0', 'type' => 'authenticated', 'resource_type' => 'video'],
                type: 'audio',
                url: 'https://res.cloudinary.com/testcloud/video/authenticated/c87hg9xfxrd4itiim3t0',
                md5: 'e522f43cf89aa0afd03387c37e2b6e29',
                name: 'c87hg9xfxrd4itiim3t0',
                originalFilename: 'c87hg9xfxrd4itiim3t0.mp3',
                version: '1371995958',
                visibility: 'protected',
                size: 12025,
                tags: [],
                metadata: [
                    'format' => 'mp3',
                    'created_at' => '2013-06-23T13:59:18Z',
                ],
                context: [
                    'test' => 'test',
                ],
            ),
            CloudinaryProvider::FOLDER_MODE_DYNAMIC,
        ];

        yield [
            [
                'asset_id' => 'a0000000000000000000000000000007',
                'public_id' => 'media/raw/new/c87hg9xfxrd4itiim3t0',
                'version' => 1371995958,
                'signature' => 'f8645b000be7d717599affc89a068157e4748276',
                'format' => 'zip',
                'resource_type' => 'raw',
                'created_at' => '2011-06-23T13:59:18Z',
                'bytes' => 12025,
                'type' => 'test',
                'secure_url' => 'https://res.cloudinary.com/testcloud/v1371995958/raw/media/raw/new/c87hg9xfxrd4itiim3t0',
                'etag' => 'e522f43cf89aa0afd03387c38e2b6e29',
                'context' => [
                    'test' => 'test',
                    'custom' => [
                        'test2' => 'test2',
                    ],
                    'original_filename' => 'test.mp4',
                ],
            ],
            new RemoteResource(
                remoteId: 'a0000000000000000000000000000007',
                providerData: ['public_id' => 'media/raw/new/c87hg9xfxrd4itiim3t0', 'type' => 'test', 'resource_type' => 'raw'],
                type: 'other',
                url: 'https://res.cloudinary.com/testcloud/raw/test/media/raw/new/c87hg9xfxrd4itiim3t0',
                md5: 'e522f43cf89aa0afd03387c38e2b6e29',
                name: 'c87hg9xfxrd4itiim3t0',
                originalFilename: 'test.mp4',
                version: '1371995958',
                visibility: 'public',
                folder: Folder::fromPath('media/raw/new'),
                size: 12025,
                tags: [],
                metadata: [
                    'format' => 'zip',
                    'created_at' => '2011-06-23T13:59:18Z',
                ],
                context: [
                    'test' => 'test',
                    'test2' => 'test2',
                ],
            ),
            CloudinaryProvider::FOLDER_MODE_FIXED,
        ];

        yield [
            [
                'asset_id' => 'a0000000000000000000000000000008',
                'public_id' => 'c87hg9xfxrd4itiim3t0',
                'version' => 1371995958,
                'signature' => 'f8645b000be7d717599affc89a068157e4748276',
                'format' => 'zip',
                'resource_type' => 'raw',
                'created_at' => '2011-06-23T13:59:18Z',
                'bytes' => 12025,
                'type' => 'test',
                'secure_url' => 'https://res.cloudinary.com/testcloud/v1371995958/raw/media/raw/new/c87hg9xfxrd4itiim3t0',
                'etag' => 'e522f43cf89aa0afd03387c38e2b6e29',
                'context' => [
                    'test' => 'test',
                    'custom' => [
                        'test2' => 'test2',
                    ],
                    'original_filename' => 'test.mp4',
                ],
                'asset_folder' => 'media/raw/new',
            ],
            new RemoteResource(
                remoteId: 'a0000000000000000000000000000008',
                providerData: ['public_id' => 'c87hg9xfxrd4itiim3t0', 'type' => 'test', 'resource_type' => 'raw'],
                type: 'other',
                url: 'https://res.cloudinary.com/testcloud/raw/test/c87hg9xfxrd4itiim3t0',
                md5: 'e522f43cf89aa0afd03387c38e2b6e29',
                name: 'c87hg9xfxrd4itiim3t0',
                originalFilename: 'test.mp4',
                version: '1371995958',
                visibility: 'public',
                folder: Folder::fromPath('media/raw/new'),
                size: 12025,
                tags: [],
                metadata: [
                    'format' => 'zip',
                    'created_at' => '2011-06-23T13:59:18Z',
                ],
                context: [
                    'test' => 'test',
                    'test2' => 'test2',
                ],
            ),
            CloudinaryProvider::FOLDER_MODE_DYNAMIC,
        ];
    }
}
