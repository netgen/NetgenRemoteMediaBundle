<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Tests\Core\Provider\Cloudinary\TransformationHandler;

use Netgen\RemoteMedia\Core\Provider\Cloudinary\TransformationHandler\Limit;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Limit::class)]
final class LimitTest extends TestCase
{
    private Limit $limit;

    #[\Override]
    protected function setUp(): void
    {
        $this->limit = new Limit();
    }

    public function testWithoutConfig(): void
    {
        self::assertSame(
            ['crop' => 'limit'],
            $this->limit->process(),
        );
    }

    #[DataProvider('dataProvider')]
    public function test(array $config, array $result): void
    {
        self::assertSame(
            $result,
            $this->limit->process($config),
        );
    }

    public static function dataProvider(): iterable
    {
        yield [
            [],
            [
                'crop' => 'limit',
            ],
        ];

        yield [
            [100],
            [
                'crop' => 'limit',
                'width' => 100,
            ],
        ];

        yield [
            [100, 200],
            [
                'crop' => 'limit',
                'width' => 100,
                'height' => 200,
            ],
        ];
    }
}
