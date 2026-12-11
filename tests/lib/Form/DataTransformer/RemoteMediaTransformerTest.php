<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Tests\Form\DataTransformer;

use Netgen\RemoteMedia\API\ProviderInterface;
use Netgen\RemoteMedia\API\Values\CropSettings;
use Netgen\RemoteMedia\API\Values\Folder;
use Netgen\RemoteMedia\API\Values\RemoteResource;
use Netgen\RemoteMedia\API\Values\RemoteResourceLocation;
use Netgen\RemoteMedia\Exception\RemoteResourceLocationNotFoundException;
use Netgen\RemoteMedia\Exception\RemoteResourceNotFoundException;
use Netgen\RemoteMedia\Form\DataTransformer\RemoteMediaTransformer;
use Netgen\RemoteMedia\Service\RemoteResourceService;
use Netgen\RemoteMedia\Tests\AbstractTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;

#[CoversClass(RemoteMediaTransformer::class)]
class RemoteMediaTransformerTest extends AbstractTestCase
{
    protected RemoteMediaTransformer $dataTransformer;

    protected MockObject|ProviderInterface $providerMock;

    protected function setUp(): void
    {
        $this->providerMock = $this->createMock(ProviderInterface::class);
        $remoteResourceService = new RemoteResourceService($this->providerMock);
        $this->dataTransformer = new RemoteMediaTransformer($this->providerMock, $remoteResourceService);
    }

    #[DataProvider('transformDataProvider')]
    public function testTransform(mixed $value, ?array $expectedData): void
    {
        self::assertSame(
            $expectedData,
            $this->dataTransformer->transform($value),
        );
    }

    public function testReverseTransformWithoutResource(): void
    {
        $data = [
            'locationId' => 5,
            'remoteId' => null,
            'type' => null,
            'tags' => null,
            'cropSettings' => null,
            'source' => null,
            'watermarkText' => null,
        ];

        self::assertNull($this->dataTransformer->reverseTransform($data));
    }

    public function testReverseTransformWithNewResource(): void
    {
        $data = [
            'locationId' => null,
            'remoteId' => 'upload|image|media/images/example.jpg',
            'type' => 'image',
            'altText' => 'Test alt text',
            'caption' => 'Test caption',
            'tags' => ['tag1', 'tag2'],
            'cropSettings' => '{"hero_image":{"x":10,"y":20,"w":1920,"h":1080}}',
            'source' => null,
            'watermarkText' => 'This is a watermark',
        ];

        $resource = new RemoteResource(
            remoteId: 'upload|image|media/images/example.jpg',
            type: 'image',
            url: 'https://cloudinary.com/test/upload/image/media/images/example.jpg',
            md5: 'e522f43cf89aa0afd03387c37e2b6e29',
            name: 'example.jpg',
            folder: Folder::fromPath('media/images'),
        );

        $this->providerMock
            ->expects(self::once())
            ->method('loadByRemoteId')
            ->with('upload|image|media/images/example.jpg')
            ->willThrowException(new RemoteResourceNotFoundException('upload|image|media/images/example.jpg'));

        $this->providerMock
            ->expects(self::once())
            ->method('loadFromRemote')
            ->with('upload|image|media/images/example.jpg')
            ->willReturn($resource);

        $expectedLocation = new RemoteResourceLocation(
            remoteResource: new RemoteResource(
                remoteId: 'upload|image|media/images/example.jpg',
                type: 'image',
                url: 'https://cloudinary.com/test/upload/image/media/images/example.jpg',
                md5: 'e522f43cf89aa0afd03387c37e2b6e29',
                name: 'example.jpg',
                folder: Folder::fromPath('media/images'),
                altText: 'Test alt text',
                caption: 'Test caption',
                tags: ['tag1', 'tag2'],
            ),
            cropSettings: [
                new CropSettings('hero_image', 10, 20, 1920, 1080),
            ],
            watermarkText: 'This is a watermark',
        );

        $this->providerMock
            ->expects(self::once())
            ->method('updateOnRemote')
            ->with($expectedLocation->getRemoteResource());

        self::assertRemoteResourceLocationSame(
            $expectedLocation,
            $this->dataTransformer->reverseTransform($data),
        );
    }

    public function testReverseTransformWithNewResourceInTwoFields(): void
    {
        $data = [
            'locationId' => null,
            'remoteId' => 'upload|image|media/images/example.jpg',
            'type' => 'image',
            'altText' => null,
            'caption' => null,
            'tags' => [],
            'cropSettings' => null,
            'source' => null,
            'watermarkText' => null,
        ];

        $this->providerMock
            ->expects(self::exactly(2))
            ->method('loadByRemoteId')
            ->with('upload|image|media/images/example.jpg')
            ->willThrowException(new RemoteResourceNotFoundException('upload|image|media/images/example.jpg'));

        $this->providerMock
            ->expects(self::once())
            ->method('loadFromRemote')
            ->with('upload|image|media/images/example.jpg')
            ->willReturn(
                new RemoteResource(
                    remoteId: 'upload|image|media/images/example.jpg',
                    type: 'image',
                    url: 'https://cloudinary.com/test/upload/image/media/images/example.jpg',
                    md5: 'e522f43cf89aa0afd03387c37e2b6e29',
                ),
            );

        $firstLocation = $this->dataTransformer->reverseTransform($data);
        $secondLocation = $this->dataTransformer->reverseTransform($data);

        self::assertInstanceOf(RemoteResourceLocation::class, $firstLocation);
        self::assertInstanceOf(RemoteResourceLocation::class, $secondLocation);
        self::assertNotSame($firstLocation, $secondLocation);
        self::assertSame($firstLocation->getRemoteResource(), $secondLocation->getRemoteResource());
    }

    public function testReverseTransformLoadsFromRemoteAgainAfterReset(): void
    {
        $data = [
            'locationId' => null,
            'remoteId' => 'upload|image|media/images/example.jpg',
            'type' => 'image',
            'altText' => null,
            'caption' => null,
            'tags' => [],
            'cropSettings' => null,
            'source' => null,
            'watermarkText' => null,
        ];

        $this->providerMock
            ->expects(self::exactly(2))
            ->method('loadByRemoteId')
            ->with('upload|image|media/images/example.jpg')
            ->willThrowException(new RemoteResourceNotFoundException('upload|image|media/images/example.jpg'));

        $this->providerMock
            ->expects(self::exactly(2))
            ->method('loadFromRemote')
            ->with('upload|image|media/images/example.jpg')
            ->willReturnCallback(
                static fn (): RemoteResource => new RemoteResource(
                    remoteId: 'upload|image|media/images/example.jpg',
                    type: 'image',
                    url: 'https://cloudinary.com/test/upload/image/media/images/example.jpg',
                    md5: 'e522f43cf89aa0afd03387c37e2b6e29',
                ),
            );

        $firstLocation = $this->dataTransformer->reverseTransform($data);
        $this->dataTransformer->reset();
        $secondLocation = $this->dataTransformer->reverseTransform($data);

        self::assertNotSame($firstLocation?->getRemoteResource(), $secondLocation?->getRemoteResource());
    }

    public function testReverseTransformLoadsFromRemoteAgainAfterResourceIsGoneFromRemote(): void
    {
        $data = [
            'locationId' => null,
            'remoteId' => 'upload|image|media/images/example.jpg',
            'type' => 'image',
            'altText' => 'Test alt text',
            'caption' => null,
            'tags' => [],
            'cropSettings' => null,
            'source' => null,
            'watermarkText' => null,
        ];

        $this->providerMock
            ->expects(self::exactly(2))
            ->method('loadByRemoteId')
            ->with('upload|image|media/images/example.jpg')
            ->willThrowException(new RemoteResourceNotFoundException('upload|image|media/images/example.jpg'));

        $this->providerMock
            ->expects(self::exactly(2))
            ->method('loadFromRemote')
            ->with('upload|image|media/images/example.jpg')
            ->willReturnCallback(
                static fn (): RemoteResource => new RemoteResource(
                    remoteId: 'upload|image|media/images/example.jpg',
                    type: 'image',
                    url: 'https://cloudinary.com/test/upload/image/media/images/example.jpg',
                    md5: 'e522f43cf89aa0afd03387c37e2b6e29',
                ),
            );

        $this->providerMock
            ->expects(self::exactly(2))
            ->method('updateOnRemote')
            ->willThrowException(new RemoteResourceNotFoundException('upload|image|media/images/example.jpg'));

        $this->providerMock
            ->expects(self::exactly(2))
            ->method('remove');

        self::assertNull($this->dataTransformer->reverseTransform($data));
        self::assertNull($this->dataTransformer->reverseTransform($data));
    }

    public function testReverseTransformWithNonExistingResource(): void
    {
        $data = [
            'locationId' => null,
            'remoteId' => 'upload|image|media/images/example.jpg',
            'type' => 'image',
            'altText' => 'Test alt text',
            'caption' => 'Test caption',
            'tags' => ['tag1', 'tag2'],
            'cropSettings' => '{"hero_image":{"x":10,"y":20,"w":1920,"h":1080}}',
            'source' => null,
            'watermarkText' => null,
        ];

        $this->providerMock
            ->expects(self::once())
            ->method('loadByRemoteId')
            ->with('upload|image|media/images/example.jpg')
            ->willThrowException(new RemoteResourceNotFoundException('upload|image|media/images/example.jpg'));

        $this->providerMock
            ->expects(self::once())
            ->method('loadFromRemote')
            ->with('upload|image|media/images/example.jpg')
            ->willThrowException(new RemoteResourceNotFoundException('upload|image|media/images/example.jpg'));

        self::assertNull($this->dataTransformer->reverseTransform($data));
    }

    public function testReverseTransformWithExistingLocation(): void
    {
        $data = [
            'locationId' => 5,
            'remoteId' => 'upload|image|media/images/example.jpg',
            'type' => 'image',
            'tags' => ['tag2'],
            'cropSettings' => null,
            'watermarkText' => 'new watermark',
        ];

        $location = new RemoteResourceLocation(
            remoteResource: new RemoteResource(
                remoteId: 'upload|image|media/images/example.jpg',
                type: 'image',
                url: 'https://cloudinary.com/test/upload/image/media/images/example.jpg',
                md5: 'e522f43cf89aa0afd03387c37e2b6e29',
                name: 'example.jpg',
                folder: Folder::fromPath('media/images'),
                tags: ['tag1', 'tag2', 'tag3'],
            ),
            cropSettings: [
                new CropSettings('hero_image', 10, 20, 1920, 1080),
            ],
        );

        $this->providerMock
            ->expects(self::once())
            ->method('loadByRemoteId')
            ->with('upload|image|media/images/example.jpg')
            ->willReturn($location->getRemoteResource());

        $this->providerMock
            ->expects(self::once())
            ->method('loadLocation')
            ->with(5)
            ->willReturn($location);

        $expectedLocation = new RemoteResourceLocation(
            remoteResource: new RemoteResource(
                remoteId: 'upload|image|media/images/example.jpg',
                type: 'image',
                url: 'https://cloudinary.com/test/upload/image/media/images/example.jpg',
                md5: 'e522f43cf89aa0afd03387c37e2b6e29',
                name: 'example.jpg',
                folder: Folder::fromPath('media/images'),
                tags: ['tag2'],
            ),
            watermarkText: 'new watermark',
        );

        $this->providerMock
            ->expects(self::once())
            ->method('updateOnRemote')
            ->with($expectedLocation->getRemoteResource());

        self::assertRemoteResourceLocationSame(
            $expectedLocation,
            $this->dataTransformer->reverseTransform($data),
        );
    }

    public function testReverseTransformWithOverridesDoesNotUpdateRemote(): void
    {
        $data = [
            'locationId' => 5,
            'remoteId' => 'upload|image|media/images/example.jpg',
            'type' => 'image',
            'altText' => 'Cloud alt text',
            'caption' => 'Cloud caption',
            'tags' => ['tag1'],
            'cropSettings' => null,
            'altTextOverride' => 'Local alt text',
            'captionOverride' => '  ',
        ];

        $location = new RemoteResourceLocation(
            remoteResource: new RemoteResource(
                remoteId: 'upload|image|media/images/example.jpg',
                type: 'image',
                url: 'https://cloudinary.com/test/upload/image/media/images/example.jpg',
                md5: 'e522f43cf89aa0afd03387c37e2b6e29',
                name: 'example.jpg',
                altText: 'Cloud alt text',
                caption: 'Cloud caption',
                tags: ['tag1'],
            ),
            id: 5,
            captionOverride: 'Old local caption',
        );

        $this->providerMock
            ->expects(self::once())
            ->method('loadByRemoteId')
            ->with('upload|image|media/images/example.jpg')
            ->willReturn($location->getRemoteResource());

        $this->providerMock
            ->expects(self::once())
            ->method('loadLocation')
            ->with(5)
            ->willReturn($location);

        $this->providerMock
            ->expects(self::never())
            ->method('updateOnRemote');

        $result = $this->dataTransformer->reverseTransform($data);

        self::assertSame('Local alt text', $result->getAltTextOverride());
        self::assertNull($result->getCaptionOverride());
        self::assertSame('Local alt text', $result->getAltText());
        self::assertSame('Cloud caption', $result->getCaption());
        self::assertSame('Cloud alt text', $result->getRemoteResource()->getAltText());
    }

    public function testReverseTransformWithResourceNotExistingOnRemoteAnymore(): void
    {
        $data = [
            'locationId' => 5,
            'remoteId' => 'upload|image|media/images/example.jpg',
            'type' => 'image',
            'tags' => ['tag2'],
            'cropSettings' => null,
            'source' => 'test',
            'caption' => 'test caption',
            'watermarkText' => 'some watermark',
        ];

        $location = new RemoteResourceLocation(
            new RemoteResource(
                remoteId: 'upload|image|media/images/example.jpg',
                type: 'image',
                url: 'https://cloudinary.com/test/upload/image/media/images/example.jpg',
                md5: 'e522f43cf89aa0afd03387c37e2b6e29',
                name: 'example.jpg',
                folder: Folder::fromPath('media/images'),
                tags: ['tag1', 'tag2', 'tag3'],
            ),
            'test',
            [
                new CropSettings('hero_image', 10, 20, 1920, 1080),
            ],
        );

        $this->providerMock
            ->expects(self::once())
            ->method('loadByRemoteId')
            ->with('upload|image|media/images/example.jpg')
            ->willReturn($location->getRemoteResource());

        $this->providerMock
            ->expects(self::once())
            ->method('loadLocation')
            ->with(5)
            ->willReturn($location);

        $this->providerMock
            ->expects(self::once())
            ->method('updateOnRemote')
            ->willThrowException(new RemoteResourceNotFoundException('upload|image|media/images/example.jpg'));

        $this->providerMock
            ->expects(self::once())
            ->method('remove')
            ->with($location->getRemoteResource());

        self::assertNull($this->dataTransformer->reverseTransform($data));
    }

    public function testReverseTransformWithExistingLocationMissingInDatabase(): void
    {
        $data = [
            'locationId' => 5,
            'remoteId' => 'upload|image|media/images/example.jpg',
            'type' => 'image',
            'tags' => ['tag2'],
            'altText' => 'Test alt text',
            'caption' => 'Test caption',
            'cropSettings' => null,
            'source' => 'test',
        ];

        $resource = new RemoteResource(
            remoteId: 'upload|image|media/images/example.jpg',
            type: 'image',
            url: 'https://cloudinary.com/test/upload/image/media/images/example.jpg',
            md5: 'e522f43cf89aa0afd03387c37e2b6e29',
            name: 'example.jpg',
            folder: Folder::fromPath('media/images'),
            altText: 'Test alt text',
            caption: 'Test caption',
            tags: ['tag2'],
        );

        $this->providerMock
            ->expects(self::once())
            ->method('loadByRemoteId')
            ->with('upload|image|media/images/example.jpg')
            ->willReturn($resource);

        $this->providerMock
            ->expects(self::once())
            ->method('loadLocation')
            ->with(5)
            ->willThrowException(new RemoteResourceLocationNotFoundException(5));

        $expectedLocation = new RemoteResourceLocation(
            new RemoteResource(
                remoteId: 'upload|image|media/images/example.jpg',
                type: 'image',
                url: 'https://cloudinary.com/test/upload/image/media/images/example.jpg',
                md5: 'e522f43cf89aa0afd03387c37e2b6e29',
                name: 'example.jpg',
                folder: Folder::fromPath('media/images'),
                altText: 'Test alt text',
                caption: 'Test caption',
                tags: ['tag2'],
            ),
            'test',
        );

        $this->providerMock
            ->expects(self::never())
            ->method('updateOnRemote')
            ->with($expectedLocation->getRemoteResource());

        self::assertRemoteResourceLocationSame(
            $expectedLocation,
            $this->dataTransformer->reverseTransform($data),
        );
    }

    public function testReverseTransformWithExistingLocationNewResource(): void
    {
        $data = [
            'locationId' => 5,
            'remoteId' => 'upload|image|media/images/new_image.jpg',
            'type' => 'image',
            'tags' => ['tag2'],
            'cropSettings' => null,
            'source' => 'some source',
        ];

        $newResource = new RemoteResource(
            remoteId: 'upload|image|media/images/new_image.jpg',
            type: 'image',
            url: 'https://cloudinary.com/test/upload/image/media/images/new_image.jpg',
            md5: 'a132fs3cf89aa0afd03387c32esb631c',
            name: 'new_image.jpg',
            folder: Folder::fromPath('media/images'),
            tags: ['tag1', 'tag2', 'tag3'],
        );

        $this->providerMock
            ->expects(self::once())
            ->method('loadByRemoteId')
            ->with('upload|image|media/images/new_image.jpg')
            ->willReturn($newResource);

        $location = new RemoteResourceLocation(
            new RemoteResource(
                remoteId: 'upload|image|media/images/example.jpg',
                type: 'image',
                url: 'https://cloudinary.com/test/upload/image/media/images/example.jpg',
                md5: 'e522f43cf89aa0afd03387c37e2b6e29',
                name: 'example.jpg',
                folder: Folder::fromPath('media/images'),
                altText: 'Test alt text',
                caption: 'Test caption',
                tags: ['tag1', 'tag2', 'tag3'],
            ),
            null,
            [
                new CropSettings('hero_image', 10, 20, 1920, 1080),
            ],
        );

        $this->providerMock
            ->expects(self::once())
            ->method('loadLocation')
            ->with(5)
            ->willReturn($location);

        $expectedLocation = new RemoteResourceLocation($newResource, 'some source');

        $this->providerMock
            ->expects(self::once())
            ->method('updateOnRemote')
            ->with($newResource);

        self::assertRemoteResourceLocationSame(
            $expectedLocation,
            $this->dataTransformer->reverseTransform($data),
        );
    }

    public static function transformDataProvider(): iterable
    {
        return [
            [
                new RemoteResource(
                    remoteId: 'upload|image|media/images/example.jpg',
                    type: 'image',
                    url: 'https://cloudinary.com/test/upload/image/media/images/example.jpg',
                    md5: 'e522f43cf89aa0afd03387c37e2b6e29',
                    name: 'example.jpg',
                ),
                null,
            ],
            [
                'test',
                null,
            ],
            [
                new RemoteResourceLocation(
                    remoteResource: new RemoteResource(
                        remoteId: 'upload|image|media/images/example.jpg',
                        type: 'image',
                        url: 'https://cloudinary.com/test/upload/image/media/images/example.jpg',
                        md5: 'e522f43cf89aa0afd03387c37e2b6e29',
                        name: 'example.jpg',
                        folder: Folder::fromPath('media/images'),
                        altText: 'Test alt text',
                        caption: 'Test caption',
                        tags: ['tag1', 'tag2'],
                    ),
                    cropSettings: [
                        new CropSettings('hero_image', 10, 20, 1920, 1080),
                    ],
                ),
                [
                    'locationId' => null,
                    'remoteId' => 'upload|image|media/images/example.jpg',
                    'type' => 'image',
                    'altText' => 'Test alt text',
                    'caption' => 'Test caption',
                    'tags' => ['tag1', 'tag2'],
                    'cropSettings' => '{"hero_image":{"x":10,"y":20,"w":1920,"h":1080}}',
                    'source' => null,
                    'watermarkText' => null,
                    'altTextOverride' => null,
                    'captionOverride' => null,
                ],
            ],
            [
                new RemoteResourceLocation(
                    remoteResource: new RemoteResource(
                        remoteId: 'upload|image|media/images/example.jpg',
                        type: 'image',
                        url: 'https://cloudinary.com/test/upload/image/media/images/example.jpg',
                        md5: 'e522f43cf89aa0afd03387c37e2b6e29',
                        name: 'example.jpg',
                    ),
                    source: 'my_source',
                    watermarkText: 'This is a watermark',
                    altTextOverride: 'Local alt text',
                    captionOverride: 'Local caption',
                ),
                [
                    'locationId' => null,
                    'remoteId' => 'upload|image|media/images/example.jpg',
                    'type' => 'image',
                    'altText' => null,
                    'caption' => null,
                    'tags' => [],
                    'cropSettings' => '[]',
                    'source' => 'my_source',
                    'watermarkText' => 'This is a watermark',
                    'altTextOverride' => 'Local alt text',
                    'captionOverride' => 'Local caption',
                ],
            ],
        ];
    }
}
