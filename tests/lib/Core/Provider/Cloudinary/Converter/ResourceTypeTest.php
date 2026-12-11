<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Tests\Core\Provider\Cloudinary\Converter;

use Netgen\RemoteMedia\API\Values\RemoteResource;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\Converter\ResourceType as ResourceTypeConverter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ResourceTypeConverter::class)]
final class ResourceTypeTest extends TestCase
{
    private ResourceTypeConverter $converter;

    #[\Override]
    protected function setUp(): void
    {
        $this->converter = new ResourceTypeConverter();
    }

    #[DataProvider('fromCloudinaryDataProvider')]
    public function testFromCloudinaryData(string $type, ?string $format, string $expectedFormat): void
    {
        self::assertSame(
            $expectedFormat,
            $this->converter->fromCloudinaryData($type, $format),
        );
    }

    #[DataProvider('toCloudinaryTypeProvider')]
    public function testToCloudinaryType(string $type, string $expectedType): void
    {
        self::assertSame(
            $expectedType,
            $this->converter->toCloudinaryType($type),
        );
    }

    public function testGetAudioFormats(): void
    {
        self::assertSame(
            ['aac', 'aiff', 'amr', 'flac', 'm4a', 'mp3', 'ogg', 'opus', 'wav'],
            $this->converter->getAudioFormats(),
        );
    }

    public function testGetDocumentFormats(): void
    {
        self::assertSame(
            ['pdf', 'doc', 'docx', 'ppt', 'pptx', 'txt'],
            $this->converter->getDocumentFormats(),
        );
    }

    public static function fromCloudinaryDataProvider(): iterable
    {
        yield ['image', null, RemoteResource::TYPE_IMAGE];

        yield ['image', 'jpg', RemoteResource::TYPE_IMAGE];

        yield ['image', 'pdf', RemoteResource::TYPE_DOCUMENT];

        yield ['video', null, RemoteResource::TYPE_VIDEO];

        yield ['video', 'mp4', RemoteResource::TYPE_VIDEO];

        yield ['video', 'mp3', RemoteResource::TYPE_AUDIO];

        yield ['video', 'wav', RemoteResource::TYPE_AUDIO];

        yield ['raw', null, RemoteResource::TYPE_OTHER];

        yield ['raw', 'zip', RemoteResource::TYPE_OTHER];

        yield ['raw', 'rar', RemoteResource::TYPE_OTHER];

        yield ['test', 'rar', RemoteResource::TYPE_OTHER];

        yield ['raw', 'doc', RemoteResource::TYPE_DOCUMENT];

        yield ['raw', 'docx', RemoteResource::TYPE_DOCUMENT];

        yield ['raw', 'ppt', RemoteResource::TYPE_DOCUMENT];

        yield ['raw', 'pptx', RemoteResource::TYPE_DOCUMENT];

        yield ['raw', 'txt', RemoteResource::TYPE_DOCUMENT];
    }

    public static function toCloudinaryTypeProvider(): iterable
    {
        yield [RemoteResource::TYPE_IMAGE, 'image'];

        yield [RemoteResource::TYPE_DOCUMENT, 'image|raw'];

        yield [RemoteResource::TYPE_VIDEO, 'video'];

        yield [RemoteResource::TYPE_AUDIO, 'video'];

        yield [RemoteResource::TYPE_OTHER, 'raw'];
    }
}
