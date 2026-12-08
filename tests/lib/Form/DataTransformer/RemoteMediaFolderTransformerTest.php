<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Tests\Form\DataTransformer;

use Netgen\RemoteMedia\API\Values\Folder;
use Netgen\RemoteMedia\Form\DataTransformer\RemoteMediaFolderTransformer;
use Netgen\RemoteMedia\Tests\AbstractTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Form\DataTransformerInterface;

#[CoversClass(RemoteMediaFolderTransformer::class)]
final class RemoteMediaFolderTransformerTest extends AbstractTestCase
{
    private DataTransformerInterface $dataTransformer;

    #[\Override]
    protected function setUp(): void
    {
        $this->dataTransformer = new RemoteMediaFolderTransformer();
    }

    #[DataProvider('transformDataProvider')]
    public function testTransform(mixed $value, ?array $expectedData): void
    {
        self::assertSame(
            $expectedData,
            $this->dataTransformer->transform($value),
        );
    }

    #[DataProvider('reverseTransformDataProvider')]
    public function testReverseTransform(mixed $value, ?Folder $expectedData): void
    {
        if ($expectedData instanceof Folder) {
            AbstractTestCase::assertFolderSame(
                $expectedData,
                $this->dataTransformer->reverseTransform($value),
            );

            return;
        }

        self::assertNull($this->dataTransformer->reverseTransform($value));
    }

    public static function transformDataProvider(): iterable
    {
        yield [
            Folder::fromPath('media'),
            ['folder' => 'media'],
        ];

        yield [
            Folder::fromPath('media/images/upload/new/products'),
            ['folder' => 'media/images/upload/new/products'],
        ];

        yield [
            'test',
            null,
        ];

        yield [
            [],
            null,
        ];

        yield [
            ['folder' => 'media/images'],
            null,
        ];

        yield [
            null,
            null,
        ];
    }

    public static function reverseTransformDataProvider(): iterable
    {
        yield [
            ['folder' => 'media'],
            Folder::fromPath('media'),
        ];

        yield [
            ['folder' => 'media/images/upload/new/products'],
            Folder::fromPath('media/images/upload/new/products'),
        ];

        yield [
            'test',
            null,
        ];

        yield [
            [],
            null,
        ];

        yield [
            ['something' => 'media/images'],
            null,
        ];

        yield [
            null,
            null,
        ];
    }
}
