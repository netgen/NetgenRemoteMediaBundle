<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Tests\Migrations\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use Netgen\RemoteMedia\Migrations\Doctrine\Version040000;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

use function array_map;

/**
 * The migration runs on MySQL only, which the tests have no access to, so
 * this checks the statements it plans and that it refuses other platforms.
 */
#[CoversClass(Version040000::class)]
final class Version040000Test extends TestCase
{
    public function testUpAddsThePositionColumn(): void
    {
        $migration = $this->createMigration(MySQL80Platform::class);

        $migration->up(new Schema());

        self::assertSame(
            ['ALTER TABLE ngrm_remote_resource_location ADD position INT DEFAULT NULL'],
            self::plannedStatements($migration),
        );
    }

    public function testDownDropsThePositionColumn(): void
    {
        $migration = $this->createMigration(MySQL80Platform::class);

        $migration->down(new Schema());

        self::assertSame(
            ['ALTER TABLE ngrm_remote_resource_location DROP position'],
            self::plannedStatements($migration),
        );
    }

    #[DataProvider('directionDataProvider')]
    public function testOtherPlatformsAreRefused(bool $up): void
    {
        $migration = $this->createMigration(AbstractPlatform::class);

        $this->expectException(AbortMigration::class);
        $this->expectExceptionMessage('Migration can only be executed safely on MySQL.');

        $up ? $migration->up(new Schema()) : $migration->down(new Schema());
    }

    public static function directionDataProvider(): iterable
    {
        return [
            'up' => [true],
            'down' => [false],
        ];
    }

    /**
     * The platform classes exist in DBAL 2, 3 and 4.
     *
     * @param class-string<AbstractPlatform> $platformClass
     */
    private function createMigration(string $platformClass): Version040000
    {
        $platform = $this->createMock($platformClass);

        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);

        return new Version040000($connection, new NullLogger());
    }

    /**
     * @return string[]
     */
    private static function plannedStatements(Version040000 $migration): array
    {
        return array_map(
            static fn (object $query): string => $query->getStatement(),
            $migration->getSql(),
        );
    }
}
