<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Tests\Migrations\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use Netgen\RemoteMedia\Migrations\Doctrine\Version040200;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

use function array_map;
use function range;
use function sprintf;

/**
 * The migration runs on MySQL only, which the tests have no access to, so
 * this checks the statements it plans and that it refuses other platforms.
 */
#[CoversClass(Version040200::class)]
final class Version040200Test extends TestCase
{
    public function testUpAddsTheColumnsAndFillsThemFromTheRemoteId(): void
    {
        $migration = $this->createMigration(MySQL80Platform::class);

        $migration->up(new Schema());

        self::assertSame(
            [
                "ALTER TABLE ngrm_remote_resource\n  ADD legacy_remote_id VARCHAR(768) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,\n  ADD provider_data JSON DEFAULT NULL,\n  ADD UNIQUE INDEX UNIQ_4B1F1DB4679F4F31 (legacy_remote_id)",
                "UPDATE ngrm_remote_resource SET\n  legacy_remote_id = remote_id,\n  provider_data = JSON_OBJECT(\n    'public_id', SUBSTRING(remote_id, CHAR_LENGTH(SUBSTRING_INDEX(remote_id, '|', 2)) + 1 + 1),\n    'type', SUBSTRING_INDEX(remote_id, '|', 1),\n    'resource_type', SUBSTRING_INDEX(SUBSTRING_INDEX(remote_id, '|', 2), '|', -1)\n  )",
                "UPDATE ngrm_remote_resource\n  SET metadata = JSON_REMOVE(metadata, '$.signature', '$.overwritten')\n  WHERE JSON_TYPE(metadata) = 'OBJECT'",
            ],
            $this->plannedStatements($migration),
        );
    }

    public function testUpAbortsAndListsTheInvalidRemoteIds(): void
    {
        $migration = $this->createMigration(
            MySQL80Platform::class,
            [
                ['id' => '3', 'remote_id' => 'upload|image|a|b'],
                ['id' => '7', 'remote_id' => 'image'],
            ],
        );

        $this->expectException(AbortMigration::class);
        $this->expectExceptionMessage("2 remote IDs are not in the \"type|resource_type|public_id\" format, nothing is changed:\nid 3: upload|image|a|b\nid 7: image");

        $migration->up(new Schema());
    }

    public function testUpListsAtMost20InvalidRemoteIds(): void
    {
        $migration = $this->createMigration(
            MySQL80Platform::class,
            array_map(
                static fn (int $id): array => ['id' => (string) $id, 'remote_id' => sprintf('invalid-%d', $id)],
                range(1, 21),
            ),
        );

        $this->expectException(AbortMigration::class);
        $this->expectExceptionMessageMatches('/id 20: invalid-20\n\.\.\.$/');

        $migration->up(new Schema());
    }

    public function testDownRebuildsTheRemoteIdsAndDropsTheColumns(): void
    {
        $migration = $this->createMigration(MySQL80Platform::class);

        $migration->down(new Schema());

        self::assertSame(
            [
                "UPDATE ngrm_remote_resource\n  SET remote_id = CONCAT_WS('|', provider_data->>'$.type', provider_data->>'$.resource_type', provider_data->>'$.public_id')\n  WHERE JSON_TYPE(provider_data->'$.public_id') = 'STRING'",
                "ALTER TABLE ngrm_remote_resource\n  DROP INDEX UNIQ_4B1F1DB4679F4F31,\n  DROP legacy_remote_id,\n  DROP provider_data",
            ],
            $this->plannedStatements($migration),
        );
    }

    public function testTheMigrationIsNotTransactional(): void
    {
        self::assertFalse($this->createMigration(MySQL80Platform::class)->isTransactional());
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
        yield 'up' => [true];

        yield 'down' => [false];
    }

    /**
     * @param class-string<AbstractPlatform> $platformClass
     * @param array<int, array<string, string>> $invalidRows
     */
    private function createMigration(string $platformClass, array $invalidRows = []): Version040200
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($this->createMock($platformClass));
        $connection->method('fetchAllAssociative')->willReturn($invalidRows);

        return new Version040200($connection, new NullLogger());
    }

    /**
     * @return string[]
     */
    private function plannedStatements(Version040200 $migration): array
    {
        return array_map(
            static fn (object $query): string => $query->getStatement(),
            $migration->getSql(),
        );
    }
}
