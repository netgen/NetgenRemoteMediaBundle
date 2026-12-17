<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Tests\Core\Provider\Cloudinary;

use Netgen\RemoteMedia\API\Values\Folder;
use Netgen\RemoteMedia\API\Values\RemoteResource;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\CloudinaryProvider;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\CloudinaryRemoteId;
use Netgen\RemoteMedia\Exception\Cloudinary\InvalidRemoteIdException;
use Netgen\RemoteMedia\Exception\NotSupportedException;
use Netgen\RemoteMedia\Tests\AbstractTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(CloudinaryRemoteId::class)]
final class CloudinaryRemoteIdTest extends AbstractTestCase
{
    public function testFromCloudinaryData(): void
    {
        $data = [
            'public_id' => 'my_test_image.jpg',
            'resource_type' => 'image',
            'type' => 'upload',
            'secure_url' => 'https://cloudinary.com/cloudname/upload/image/my_test_image.jpg',
            'size' => 23456,
        ];

        $remoteId = CloudinaryRemoteId::fromCloudinaryData($data);

        self::assertSame(
            'upload|image|my_test_image.jpg',
            $remoteId->getRemoteId(),
        );

        self::assertSame(
            'my_test_image.jpg',
            $remoteId->getResourceId(),
        );

        self::assertSame(
            'image',
            $remoteId->getResourceType(),
        );

        self::assertSame(
            'upload',
            $remoteId->getType(),
        );

        self::assertNull($remoteId->getFolder());
    }

    public function testFromCloudinaryDataRenameNotification(): void
    {
        $data = [
            'from_public_id' => 'folder/my_test_image.jpg',
            'to_public_id' => 'folder/subfolder/my_test_image_2.jpg',
            'resource_type' => 'image',
            'type' => 'upload',
            'secure_url' => 'https://cloudinary.com/cloudname/upload/image/folder/subfolder/my_test_image_2.jpg',
            'size' => 23456,
        ];

        $remoteId = CloudinaryRemoteId::fromCloudinaryData($data);

        self::assertSame(
            'upload|image|folder/subfolder/my_test_image_2.jpg',
            $remoteId->getRemoteId(),
        );

        self::assertSame(
            'folder/subfolder/my_test_image_2.jpg',
            $remoteId->getResourceId(),
        );

        self::assertSame(
            'image',
            $remoteId->getResourceType(),
        );

        self::assertSame(
            'upload',
            $remoteId->getType(),
        );

        self::assertFolderSame(
            Folder::fromPath('folder/subfolder'),
            $remoteId->getFolder(),
        );
    }

    public function testFromRemoteId(): void
    {
        $remoteId = CloudinaryRemoteId::fromRemoteId('private|video|media/videos/my_test_video.mp4');

        self::assertSame(
            'private|video|media/videos/my_test_video.mp4',
            $remoteId->getRemoteId(),
        );

        self::assertSame(
            'media/videos/my_test_video.mp4',
            $remoteId->getResourceId(),
        );

        self::assertSame(
            'video',
            $remoteId->getResourceType(),
        );

        self::assertSame(
            'private',
            $remoteId->getType(),
        );

        self::assertFolderSame(
            Folder::fromPath('media/videos'),
            $remoteId->getFolder(),
        );
    }

    public function testFromRemoteIdInDynamicFolderMode(): void
    {
        $remoteId = CloudinaryRemoteId::fromRemoteId(
            'private|video|media/videos/my_test_video.mp4',
            CloudinaryProvider::FOLDER_MODE_DYNAMIC,
        );

        self::assertSame(
            'private|video|media/videos/my_test_video.mp4',
            $remoteId->getRemoteId(),
        );

        self::assertSame(
            'media/videos/my_test_video.mp4',
            $remoteId->getResourceId(),
        );

        self::assertSame(
            'video',
            $remoteId->getResourceType(),
        );

        self::assertSame(
            'private',
            $remoteId->getType(),
        );

        self::expectException(NotSupportedException::class);
        self::expectExceptionMessage('Provider "Cloudinary" does not support "fetching folder from path in "dynamic" folder mode".');

        $remoteId->getFolder();
    }

    public function testFromInvalidRemoteId(): void
    {
        self::expectException(InvalidRemoteIdException::class);

        CloudinaryRemoteId::fromRemoteId('some_image.jpg');
    }

    public function testFromHalfInvalidRemoteId(): void
    {
        self::expectException(InvalidRemoteIdException::class);

        CloudinaryRemoteId::fromRemoteId('image|some_image.jpg');
    }

    public function testMove(): void
    {
        $cloudinaryRemoteId = CloudinaryRemoteId::fromRemoteId('upload|image|media/images/some_image.jpg');
        $cloudinaryRemoteId->move(Folder::fromPath('new/media/images'));

        self::assertSame('upload|image|new/media/images/some_image.jpg', $cloudinaryRemoteId->getRemoteId());
        self::assertSame('new/media/images/some_image.jpg', $cloudinaryRemoteId->getResourceId());
        self::assertSame('upload', $cloudinaryRemoteId->getType());
        self::assertSame('image', $cloudinaryRemoteId->getResourceType());
        self::assertFolderSame(Folder::fromPath('new/media/images'), $cloudinaryRemoteId->getFolder());
    }

    public function testMoveToRoot(): void
    {
        $cloudinaryRemoteId = CloudinaryRemoteId::fromRemoteId('upload|image|media/images/some_image.jpg');
        $cloudinaryRemoteId->move(null);

        self::assertSame('upload|image|some_image.jpg', $cloudinaryRemoteId->getRemoteId());
        self::assertSame('some_image.jpg', $cloudinaryRemoteId->getResourceId());
        self::assertSame('upload', $cloudinaryRemoteId->getType());
        self::assertSame('image', $cloudinaryRemoteId->getResourceType());
        self::assertNull($cloudinaryRemoteId->getFolder());
    }

    public function testMoveFromRoot(): void
    {
        $cloudinaryRemoteId = CloudinaryRemoteId::fromRemoteId('upload|image|some_image.jpg');
        $cloudinaryRemoteId->move(Folder::fromPath('new/media/images'));

        self::assertSame('upload|image|new/media/images/some_image.jpg', $cloudinaryRemoteId->getRemoteId());
        self::assertSame('new/media/images/some_image.jpg', $cloudinaryRemoteId->getResourceId());
        self::assertSame('upload', $cloudinaryRemoteId->getType());
        self::assertSame('image', $cloudinaryRemoteId->getResourceType());
        self::assertFolderSame(Folder::fromPath('new/media/images'), $cloudinaryRemoteId->getFolder());
    }

    public function testMoveDynamicFolder(): void
    {
        $cloudinaryRemoteId = CloudinaryRemoteId::fromRemoteId('upload|image|some_image.jpg', CloudinaryProvider::FOLDER_MODE_DYNAMIC);

        self::expectException(NotSupportedException::class);
        self::expectExceptionMessage('Provider "Cloudinary" does not support "moving to folder via public ID in dynamic folder mode".');

        $cloudinaryRemoteId->move(Folder::fromPath('test'));
    }

    public function testFromCloudinaryDataWithAssetId(): void
    {
        $remoteId = CloudinaryRemoteId::fromCloudinaryData(
            ['asset_id' => 'a1b2', 'public_id' => 'media/sample', 'type' => 'upload', 'resource_type' => 'video'],
            CloudinaryProvider::FOLDER_MODE_DYNAMIC,
        );

        self::assertSame('a1b2', $remoteId->getAssetId());
        self::assertSame('a1b2', $remoteId->getRemoteId());
        self::assertSame('upload|video|media/sample', $remoteId->getLegacyRemoteId());
        self::assertSame(CloudinaryProvider::FOLDER_MODE_DYNAMIC, $remoteId->getFolderMode());
        self::assertSame(['public_id' => 'media/sample', 'type' => 'upload', 'resource_type' => 'video'], $remoteId->getProviderData());
    }

    public function testFromCloudinaryDataWithNumericPublicId(): void
    {
        self::assertSame('2024', CloudinaryRemoteId::fromCloudinaryData(['public_id' => 2024])->getResourceId());
    }

    public function testFromResource(): void
    {
        $resource = new RemoteResource(
            remoteId: 'a1b2',
            type: 'image',
            url: 'https://res.cloudinary.com/demo/image/private/media/sample.jpg',
            md5: 'md5',
            providerData: ['public_id' => 'media/sample', 'type' => 'private', 'resource_type' => 'image'],
        );

        $remoteId = CloudinaryRemoteId::fromResource($resource);

        self::assertSame('a1b2', $remoteId->getAssetId());
        self::assertSame('private', $remoteId->getType());
        self::assertSame('image', $remoteId->getResourceType());
        self::assertSame('media/sample', $remoteId->getResourceId());
        self::assertSame('media', $remoteId->getFolder()?->getPath());
    }

    public function testFromResourceWithLegacyRemoteIdAndProviderData(): void
    {
        $resource = new RemoteResource(
            remoteId: 'upload|image|media/sample',
            type: 'image',
            url: 'https://res.cloudinary.com/demo/image/upload/media/sample.jpg',
            md5: 'md5',
            providerData: ['public_id' => 'media/sample', 'type' => 'upload', 'resource_type' => 'image'],
        );

        $remoteId = CloudinaryRemoteId::fromResource($resource);

        self::assertNull($remoteId->getAssetId());
        self::assertSame('upload|image|media/sample', $remoteId->getRemoteId());
    }

    public function testFromResourceWithoutProviderDataParsesTheLegacyRemoteId(): void
    {
        $resource = new RemoteResource(remoteId: 'upload|video|media/sample', type: 'video', url: 'https://example.com', md5: 'md5');

        $remoteId = CloudinaryRemoteId::fromResource($resource);

        self::assertNull($remoteId->getAssetId());
        self::assertSame('video', $remoteId->getResourceType());
        self::assertSame('media/sample', $remoteId->getResourceId());
    }

    public function testFromResourceWithoutProviderDataAndWithAssetId(): void
    {
        $resource = new RemoteResource(remoteId: 'a1b2', type: 'image', url: 'https://example.com', md5: 'md5');

        self::expectException(InvalidRemoteIdException::class);

        CloudinaryRemoteId::fromResource($resource);
    }

    public function testIsLegacyRemoteId(): void
    {
        self::assertTrue(CloudinaryRemoteId::isLegacyRemoteId('upload|image|sample'));
        self::assertFalse(CloudinaryRemoteId::isLegacyRemoteId('ede59e6d3befdc65a8adc2f381c0f96f'));
    }

    public function testMoveKeepsTheAssetId(): void
    {
        $remoteId = new CloudinaryRemoteId('upload', 'image', 'old/sample', CloudinaryProvider::FOLDER_MODE_FIXED, 'a1b2');

        $moved = (clone $remoteId)->move(Folder::fromPath('new'));

        self::assertSame('new/sample', $moved->getResourceId());
        self::assertSame('a1b2', $moved->getAssetId());
        self::assertSame('old/sample', $remoteId->getResourceId());
    }
}
