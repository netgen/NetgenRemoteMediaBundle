<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Tests\Core\Provider\Cloudinary\TransformationHandler;

use Netgen\RemoteMedia\Core\Provider\Cloudinary\TransformationHandler\Lfill;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Lfill::class)]
final class LfillTest extends TestCase
{
    private Lfill $lfill;

    #[\Override]
    protected function setUp(): void
    {
        $this->lfill = new Lfill();
    }

    public function testWithoutConfig(): void
    {
        self::assertSame(
            ['crop' => 'lfill'],
            $this->lfill->process(),
        );
    }

    #[DataProvider('dataProvider')]
    public function test(array $config, array $result): void
    {
        self::assertSame(
            $result,
            $this->lfill->process($config),
        );
    }

    public static function dataProvider(): iterable
    {
        yield [
            [],
            [
                'crop' => 'lfill',
            ],
        ];

        yield [
            [100],
            [
                'crop' => 'lfill',
                'width' => 100,
            ],
        ];

        yield [
            [100, 200],
            [
                'crop' => 'lfill',
                'width' => 100,
                'height' => 200,
            ],
        ];
    }
}
