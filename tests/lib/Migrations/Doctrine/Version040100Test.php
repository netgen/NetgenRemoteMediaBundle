<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Tests\Migrations\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use Netgen\RemoteMedia\API\Values\CropSettings;
use Netgen\RemoteMedia\API\Values\Folder;
use Netgen\RemoteMedia\Migrations\Doctrine\Version040100;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use stdClass;

use function array_map;
use function serialize;
use function str_contains;
use function str_replace;
use function substr_count;

/**
 * The migration runs on MySQL only, which the tests have no access to, so
 * this checks the statements it plans from the rows it reads.
 */
#[CoversClass(Version040100::class)]
final class Version040100Test extends TestCase
{
    public function testUpConvertsTheValuesAndChangesTheColumns(): void
    {
        $migration = $this->createMigration(
            MySQL80Platform::class,
            [
                [
                    'id' => '1',
                    'folder' => serialize(new Folder('child', new Folder('root'))),
                    'tags' => serialize(['a', 'b']),
                    'metadata' => serialize(['width' => 10]),
                    'context' => serialize([]),
                ],
                [
                    'id' => '2',
                    'folder' => null,
                    'tags' => serialize(['a', 'b']),
                    'metadata' => 'N;',
                    'context' => serialize([]),
                ],
            ],
            [
                ['id' => '5', 'crop_settings' => serialize([new CropSettings('small', 1, 2, 3, 4)])],
            ],
        );

        $migration->up(new Schema());

        self::assertSame(
            [
                "UPDATE ngrm_remote_resource SET folder = CASE id WHEN 1 THEN 'root/child' END WHERE id IN (1)",
                "UPDATE ngrm_remote_resource SET tags = CASE id WHEN 1 THEN '[\"a\",\"b\"]' WHEN 2 THEN '[\"a\",\"b\"]' END WHERE id IN (1, 2)",
                "UPDATE ngrm_remote_resource SET metadata = CASE id WHEN 1 THEN '{\"width\":10}' WHEN 2 THEN NULL END WHERE id IN (1, 2)",
                "UPDATE ngrm_remote_resource SET context = CASE id WHEN 1 THEN '[]' WHEN 2 THEN '[]' END WHERE id IN (1, 2)",
                "UPDATE ngrm_remote_resource_location SET crop_settings = CASE id WHEN 5 THEN '[{\"variationName\":\"small\",\"x\":1,\"y\":2,\"width\":3,\"height\":4}]' END WHERE id IN (5)",
                "ALTER TABLE ngrm_remote_resource\n  MODIFY folder TEXT DEFAULT NULL,\n  MODIFY tags JSON DEFAULT NULL,\n  MODIFY metadata JSON DEFAULT NULL,\n  MODIFY context JSON DEFAULT NULL",
                'ALTER TABLE ngrm_remote_resource_location MODIFY crop_settings JSON NOT NULL',
            ],
            self::plannedStatements($migration),
        );
    }

    public function testDownChangesTheColumnsAndConvertsTheValuesBack(): void
    {
        $migration = $this->createMigration(
            MySQL80Platform::class,
            [
                ['id' => '1', 'folder' => 'root/child', 'tags' => '["a", "b"]', 'metadata' => null, 'context' => '[]'],
            ],
            [
                ['id' => '5', 'crop_settings' => '[{"x": 1, "y": 2, "width": 3, "height": 4, "variationName": "small"}]'],
            ],
        );

        $migration->down(new Schema());

        self::assertSame(
            [
                "ALTER TABLE ngrm_remote_resource\n  MODIFY folder LONGTEXT DEFAULT NULL COMMENT '(DC2Type:object)',\n  MODIFY tags LONGTEXT DEFAULT NULL COMMENT '(DC2Type:array)',\n  MODIFY metadata LONGTEXT DEFAULT NULL COMMENT '(DC2Type:array)',\n  MODIFY context LONGTEXT DEFAULT NULL COMMENT '(DC2Type:array)'",
                "ALTER TABLE ngrm_remote_resource_location MODIFY crop_settings LONGTEXT NOT NULL COMMENT '(DC2Type:array)'",
                'UPDATE ngrm_remote_resource SET folder = CASE id WHEN 1 THEN ' . self::quote(serialize(new Folder('child', new Folder('root')))) . ' END WHERE id IN (1)',
                'UPDATE ngrm_remote_resource SET tags = CASE id WHEN 1 THEN ' . self::quote(serialize(['a', 'b'])) . ' END WHERE id IN (1)',
                'UPDATE ngrm_remote_resource SET context = CASE id WHEN 1 THEN ' . self::quote(serialize([])) . ' END WHERE id IN (1)',
                'UPDATE ngrm_remote_resource_location SET crop_settings = CASE id WHEN 5 THEN ' . self::quote(serialize([new CropSettings('small', 1, 2, 3, 4)])) . ' END WHERE id IN (5)',
            ],
            self::plannedStatements($migration),
        );
    }

    public function testUpKeepsANumericFolderPathAString(): void
    {
        $migration = $this->createMigration(
            MySQL80Platform::class,
            [
                ['id' => '1', 'folder' => serialize(new Folder('2024')), 'tags' => null, 'metadata' => null, 'context' => null],
            ],
            [],
        );

        $migration->up(new Schema());

        self::assertSame(
            "UPDATE ngrm_remote_resource SET folder = CASE id WHEN 1 THEN '2024' END WHERE id IN (1)",
            self::plannedStatements($migration)[0],
        );
    }

    public function testUpWritesAColumnInBatchesOf1000Rows(): void
    {
        $rows = [];
        for ($id = 1; $id <= 1001; ++$id) {
            $rows[] = ['id' => (string) $id, 'folder' => null, 'tags' => serialize(['a']), 'metadata' => null, 'context' => null];
        }

        $migration = $this->createMigration(MySQL80Platform::class, $rows, []);

        $migration->up(new Schema());

        $statements = self::plannedStatements($migration);

        self::assertCount(4, $statements);
        self::assertSame(1000, substr_count($statements[0], ' WHEN '));
        self::assertSame('UPDATE ngrm_remote_resource SET tags = CASE id WHEN 1001 THEN \'["a"]\' END WHERE id IN (1001)', $statements[1]);
    }

    public function testUpWithoutRowsOnlyChangesTheColumns(): void
    {
        $migration = $this->createMigration(MySQL80Platform::class, [], []);

        $migration->up(new Schema());

        self::assertCount(2, $migration->getSql());
    }

    public function testUpAbortsAndListsTheValuesWhichCantBeConverted(): void
    {
        $migration = $this->createMigration(
            MySQL80Platform::class,
            [
                ['id' => '1', 'folder' => null, 'tags' => 'broken', 'metadata' => serialize(['o' => new stdClass()]), 'context' => null],
                ['id' => '2', 'folder' => null, 'tags' => null, 'metadata' => null, 'context' => null],
            ],
            [],
        );

        $this->expectException(AbortMigration::class);
        $this->expectExceptionMessage(
            "2 values of ngrm_remote_resource can't be converted, nothing is changed:\n"
            . "ngrm_remote_resource.tags, id 1: The value is not a valid serialized value.\n"
            . "ngrm_remote_resource.metadata, id 1: The value can't be stored as JSON without changes, it contains objects.",
        );

        $migration->up(new Schema());
    }

    #[DataProvider('directionDataProvider')]
    public function testOtherPlatformsAreRefused(bool $up): void
    {
        $migration = $this->createMigration(AbstractPlatform::class, [], []);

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
     * @param array<array<string, ?string>> $resourceRows
     * @param array<array<string, ?string>> $locationRows
     */
    private function createMigration(string $platformClass, array $resourceRows, array $locationRows): Version040100
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($this->createMock($platformClass));
        $connection->method('quote')->willReturnCallback(self::quote(...));
        $connection->method('fetchAllAssociative')->willReturnCallback(
            static fn (string $sql): array => str_contains($sql, 'FROM ngrm_remote_resource_location ')
                ? $locationRows
                : $resourceRows,
        );

        return new Version040100($connection, new NullLogger());
    }

    /**
     * @return string[]
     */
    private static function plannedStatements(Version040100 $migration): array
    {
        return array_map(
            static fn (object $query): string => $query->getStatement(),
            $migration->getSql(),
        );
    }

    private static function quote(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }
}
