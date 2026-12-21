<?php

declare(strict_types=1);

namespace Netgen\Bundle\RemoteMediaBundle\Tests\Command;

use Cloudinary\Api\ApiResponse;
use Cloudinary\Api\Exception\RateLimited;
use Cloudinary\Api\Search\SearchApi;
use Cloudinary\Configuration\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception;
use Doctrine\ORM\EntityManagerInterface;
use Netgen\Bundle\RemoteMediaBundle\Command\BackfillCloudinaryAssetIdsCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function array_map;
use function array_values;
use function file;
use function gmdate;
use function method_exists;
use function str_getcsv;
use function sys_get_temp_dir;
use function tempnam;
use function time;
use function unlink;

use const FILE_IGNORE_NEW_LINES;

#[CoversClass(BackfillCloudinaryAssetIdsCommand::class)]
final class BackfillCloudinaryAssetIdsCommandTest extends TestCase
{
    private Connection $connection;

    private MockObject&SearchApi $searchApi;

    private CommandTester $commandTester;

    private string $reportPath;

    /** @var int[] */
    private array $sleeps = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE ngrm_remote_resource (id INTEGER PRIMARY KEY, remote_id VARCHAR(768) NOT NULL UNIQUE, legacy_remote_id VARCHAR(768) DEFAULT NULL UNIQUE, provider_data TEXT DEFAULT NULL, md5 VARCHAR(64) NOT NULL)');
        $this->connection->executeStatement('CREATE TABLE ngrm_remote_resource_location (id INTEGER PRIMARY KEY, remote_resource_id INTEGER NOT NULL)');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->connection);

        $this->searchApi = $this->createMock(SearchApi::class);
        $this->searchApi->method('expression')->willReturnSelf();
        $this->searchApi->method('fields')->willReturnSelf();
        $this->searchApi->method('maxResults')->willReturnSelf();
        $this->searchApi->method('nextCursor')->willReturnSelf();

        $command = new BackfillCloudinaryAssetIdsCommand(
            $entityManager,
            new Configuration(['cloud' => ['cloud_name' => 'test', 'api_key' => 'key', 'api_secret' => 'secret']]),
        );
        $command->setSearchApi($this->searchApi, function (int $seconds): void {
            $this->sleeps[] = $seconds;
        });

        $application = new Application();
        method_exists($application, 'addCommand') ? $application->addCommand($command) : $application->add($command);

        $this->commandTester = new CommandTester($application->find('netgen:remote_media:cloudinary:backfill_asset_ids'));
        $this->reportPath = (string) tempnam(sys_get_temp_dir(), 'ngrm_backfill_test');
    }

    #[\Override]
    protected function tearDown(): void
    {
        @unlink($this->reportPath);
    }

    public function testWithoutForceOnlyWritesTheReport(): void
    {
        $this->insertResources();
        $this->willListAssets($this->assetPages());

        $this->commandTester->execute(['--report' => $this->reportPath]);

        $this->commandTester->assertCommandIsSuccessful();
        self::assertStringContainsString('Nothing was changed', $this->commandTester->getDisplay());
        self::assertSame($this->storedRows(), $this->initialRows());
        self::assertSame(
            [
                ['id', 'legacy_remote_id', 'status', 'asset_id', 'locations', 'note'],
                ['1', 'upload|image|media/a.jpg', 'matched', 'aaa', '1', ''],
                ['2', 'upload|video|media/b', 'matched', 'bbb', '0', ''],
                ['3', 'upload|image|media/renamed-meanwhile', 'candidate', '', '2', 'Assets with the same MD5: upload|image|media/new-name'],
                ['4', 'upload|image|media/gone', 'missing', '', '0', ''],
                ['5', 'upload|image|media/gone-with-location', 'missing', '', '1', ''],
                ['6', 'upload|image|media/duplicate', 'duplicate', 'ccc', '0', 'The asset ID is the remote ID of the resource with ID 7.'],
            ],
            $this->report(),
        );
    }

    public function testForceWritesTheAssetIdsAndKeepsTheLegacyRemoteIds(): void
    {
        $this->insertResources();
        $this->willListAssets($this->assetPages());

        $this->commandTester->execute(['--report' => $this->reportPath, '--force' => true]);

        $this->commandTester->assertCommandIsSuccessful();
        self::assertSame(
            [
                ['1', 'aaa', 'upload|image|media/a.jpg'],
                ['2', 'bbb', 'upload|video|media/b'],
                ['3', 'upload|image|media/renamed-meanwhile', 'upload|image|media/renamed-meanwhile'],
                ['4', 'upload|image|media/gone', 'upload|image|media/gone'],
                ['5', 'upload|image|media/gone-with-location', 'upload|image|media/gone-with-location'],
                ['6', 'upload|image|media/duplicate', 'upload|image|media/duplicate'],
                ['7', 'ccc', null],
            ],
            $this->storedRows(),
        );
    }

    public function testDeleteMissingDeletesOnlyMissingResourcesWithoutLocations(): void
    {
        $this->insertResources();
        $this->willListAssets($this->assetPages());

        $this->commandTester->execute(['--report' => $this->reportPath, '--force' => true, '--delete-missing' => true]);

        $this->commandTester->assertCommandIsSuccessful();
        self::assertSame(['1', '2', '3', '5', '6', '7'], array_map(static fn (array $row): string => $row[0], $this->storedRows()));
        self::assertSame('deleted', $this->report()[4][2]);
    }

    public function testDeleteMissingDeletesNothingIfTheListingIsIncomplete(): void
    {
        $this->insertResources();

        $pages = $this->assetPages();
        $pages[0][0]['total_count'] = 6;
        $this->willListAssets($pages);

        $this->commandTester->execute(['--report' => $this->reportPath, '--force' => true, '--delete-missing' => true]);

        $this->commandTester->assertCommandIsSuccessful();
        self::assertStringContainsString('Fewer assets were listed than the Search API counted', $this->commandTester->getDisplay());
        self::assertCount(7, $this->storedRows());
        self::assertSame('aaa', $this->storedRows()[0][1]);
    }

    public function testForceWritesTheProviderDataOfResourcesStoredBy3xAfterTheMigration(): void
    {
        // Stored by a 3.x pod after the migration: no legacy remote ID, no provider data.
        $this->connection->insert('ngrm_remote_resource', ['id' => 1, 'remote_id' => 'upload|image|media/a.jpg', 'md5' => 'md5-1']);
        // Its old remote ID was taken by another resource, which was switched to its asset ID meanwhile.
        $this->connection->insert('ngrm_remote_resource', ['id' => 2, 'remote_id' => 'upload|video|media/b', 'md5' => 'md5-2']);
        $this->connection->insert('ngrm_remote_resource', ['id' => 3, 'remote_id' => 'old', 'legacy_remote_id' => 'upload|video|media/b', 'provider_data' => '{"public_id":"media/b-renamed","type":"upload","resource_type":"video"}', 'md5' => 'md5-3']);
        $this->willListAssets($this->assetPages());

        $this->commandTester->execute(['--report' => $this->reportPath, '--force' => true]);

        $this->commandTester->assertCommandIsSuccessful();
        self::assertSame(
            [
                ['1', 'aaa', 'upload|image|media/a.jpg', '{"public_id":"media\/a.jpg","type":"upload","resource_type":"image"}'],
                ['2', 'bbb', null, '{"public_id":"media\/b","type":"upload","resource_type":"video"}'],
                ['3', 'old', 'upload|video|media/b', '{"public_id":"media/b-renamed","type":"upload","resource_type":"video"}'],
            ],
            array_map(
                static fn (array $row): array => [(string) $row['id'], (string) $row['remote_id'], $row['legacy_remote_id'], $row['provider_data']],
                $this->connection->fetchAllAssociative('SELECT id, remote_id, legacy_remote_id, provider_data FROM ngrm_remote_resource ORDER BY id'),
            ),
        );
    }

    public function testForceRebuildsTheProviderDataOfAResourceRenamedBy3x(): void
    {
        // The migration filled the row, then a 3.x pod handled a rename notification: the remote ID changed, the provider data didn't.
        $this->connection->insert('ngrm_remote_resource', ['id' => 1, 'remote_id' => 'upload|image|media/a.jpg', 'legacy_remote_id' => 'upload|image|media/old.jpg', 'provider_data' => '{"public_id":"media/old.jpg","type":"upload","resource_type":"image"}', 'md5' => 'md5-1']);
        $this->willListAssets($this->assetPages());

        $this->commandTester->execute(['--report' => $this->reportPath, '--force' => true]);

        $this->commandTester->assertCommandIsSuccessful();
        self::assertSame(
            ['aaa', 'upload|image|media/old.jpg', '{"public_id":"media\/a.jpg","type":"upload","resource_type":"image"}'],
            array_values($this->connection->fetchAssociative('SELECT remote_id, legacy_remote_id, provider_data FROM ngrm_remote_resource WHERE id = 1')),
        );
    }

    public function testTheReportSaysDeletedOnlyForDeletedResources(): void
    {
        $this->insertResources();
        $this->willListAssets($this->assetPages());
        // The resource got a location between the listing and the delete.
        $this->connection->executeStatement('CREATE TRIGGER keep BEFORE DELETE ON ngrm_remote_resource WHEN OLD.id = 4 BEGIN SELECT RAISE(IGNORE); END');

        $this->commandTester->execute(['--report' => $this->reportPath, '--force' => true, '--delete-missing' => true]);

        $this->commandTester->assertCommandIsSuccessful();
        self::assertSame('missing', $this->report()[4][2]);
        self::assertCount(7, $this->storedRows());
    }

    public function testRetriesWhenTheRateLimitIsReached(): void
    {
        $this->connection->insert('ngrm_remote_resource', ['id' => 1, 'remote_id' => 'upload|image|a', 'legacy_remote_id' => 'upload|image|a', 'md5' => 'x']);

        $this->searchApi
            ->method('execute')
            ->willReturnOnConsecutiveCalls(
                self::throwException(new RateLimited('Rate Limit Exceeded')),
                new ApiResponse(['resources' => [['asset_id' => 'aaa', 'public_id' => 'a', 'type' => 'upload', 'resource_type' => 'image', 'etag' => 'x']]], []),
            );

        $this->commandTester->execute(['--report' => $this->reportPath, '--force' => true]);

        $this->commandTester->assertCommandIsSuccessful();
        self::assertSame([60], $this->sleeps);
        self::assertSame([['1', 'aaa', 'upload|image|a']], $this->storedRows());
    }

    public function testTheReportIsWrittenWhenWritingFails(): void
    {
        $this->insertResources();
        $this->willListAssets($this->assetPages());
        $this->connection->executeStatement('CREATE TRIGGER fail BEFORE UPDATE ON ngrm_remote_resource BEGIN SELECT RAISE(ABORT, \'fail\'); END');

        try {
            $this->commandTester->execute(['--report' => $this->reportPath, '--force' => true]);
            self::fail('Writing should fail.');
        } catch (Exception) {
        }

        self::assertCount(7, $this->report());
    }

    public function testAWrongReportPathFailsBeforeListing(): void
    {
        $this->insertResources();
        $this->searchApi->expects(self::never())->method('execute');

        $this->expectException(RuntimeException::class);

        $this->commandTester->execute(['--report' => '/nonexistent/dir/report.csv']);
    }

    public function testDeleteMissingNeedsForce(): void
    {
        $this->searchApi->expects(self::never())->method('execute');

        $this->commandTester->execute(['--report' => $this->reportPath, '--delete-missing' => true]);

        self::assertSame(Command::INVALID, $this->commandTester->getStatusCode());
    }

    public function testNothingToDo(): void
    {
        $this->connection->insert('ngrm_remote_resource', ['id' => 1, 'remote_id' => 'aaa', 'md5' => 'x']);
        $this->searchApi->expects(self::never())->method('execute');

        $this->commandTester->execute(['--report' => $this->reportPath]);

        $this->commandTester->assertCommandIsSuccessful();
        self::assertStringContainsString('All resources have asset IDs.', $this->commandTester->getDisplay());
    }

    public function testWaitsWhenTheRateLimitIsAlmostReached(): void
    {
        $this->connection->insert('ngrm_remote_resource', ['id' => 1, 'remote_id' => 'upload|image|a', 'legacy_remote_id' => 'upload|image|a', 'md5' => 'x']);

        $this->willListAssets(
            [
                [['resources' => [], 'next_cursor' => 'next'], ['X-FeatureRateLimit-Limit' => ['500'], 'X-FeatureRateLimit-Remaining' => ['5'], 'X-FeatureRateLimit-Reset' => [gmdate('D, d M Y H:i:s \G\M\T', time() + 60)]]],
                [['resources' => [['asset_id' => 'aaa', 'public_id' => 'a', 'type' => 'upload', 'resource_type' => 'image', 'etag' => 'x']]], []],
            ],
        );

        $this->commandTester->execute(['--report' => $this->reportPath, '--force' => true]);

        self::assertCount(1, $this->sleeps);
        self::assertGreaterThan(50, $this->sleeps[0]);
        self::assertSame([['1', 'aaa', 'upload|image|a']], $this->storedRows());
    }

    /**
     * The rows have the legacy remote IDs which the migration copied, except row 7, a resource stored after 4.0.
     */
    private function insertResources(): void
    {
        foreach ($this->initialRows() as [$id, $remoteId, $legacyRemoteId]) {
            $this->connection->insert('ngrm_remote_resource', ['id' => $id, 'remote_id' => $remoteId, 'legacy_remote_id' => $legacyRemoteId, 'md5' => 'md5-' . $id]);
        }

        $this->connection->insert('ngrm_remote_resource_location', ['id' => 1, 'remote_resource_id' => 1]);
        $this->connection->insert('ngrm_remote_resource_location', ['id' => 2, 'remote_resource_id' => 3]);
        $this->connection->insert('ngrm_remote_resource_location', ['id' => 3, 'remote_resource_id' => 3]);
        $this->connection->insert('ngrm_remote_resource_location', ['id' => 4, 'remote_resource_id' => 5]);
    }

    /**
     * @return array<int, array{0: string, 1: string, 2: ?string}>
     */
    private function initialRows(): array
    {
        return [
            ['1', 'upload|image|media/a.jpg', 'upload|image|media/a.jpg'],
            ['2', 'upload|video|media/b', 'upload|video|media/b'],
            ['3', 'upload|image|media/renamed-meanwhile', 'upload|image|media/renamed-meanwhile'],
            ['4', 'upload|image|media/gone', 'upload|image|media/gone'],
            ['5', 'upload|image|media/gone-with-location', 'upload|image|media/gone-with-location'],
            ['6', 'upload|image|media/duplicate', 'upload|image|media/duplicate'],
            ['7', 'ccc', null],
        ];
    }

    private function assetPages(): array
    {
        return [
            [
                [
                    'resources' => [
                        ['asset_id' => 'aaa', 'public_id' => 'media/a.jpg', 'type' => 'upload', 'resource_type' => 'image', 'etag' => 'md5-1'],
                        ['asset_id' => 'zzz', 'public_id' => 'media/not-stored', 'type' => 'upload', 'resource_type' => 'image', 'etag' => 'other'],
                    ],
                    'total_count' => 5,
                    'next_cursor' => 'page2',
                ],
                [],
            ],
            [
                [
                    'resources' => [
                        ['asset_id' => 'bbb', 'public_id' => 'media/b', 'type' => 'upload', 'resource_type' => 'video', 'etag' => 'md5-2'],
                        ['asset_id' => 'ddd', 'public_id' => 'media/new-name', 'type' => 'upload', 'resource_type' => 'image', 'etag' => 'md5-3'],
                        ['asset_id' => 'ccc', 'public_id' => 'media/duplicate', 'type' => 'upload', 'resource_type' => 'image', 'etag' => 'md5-6'],
                    ],
                ],
                [],
            ],
        ];
    }

    /**
     * @param array<int, array{0: array<string, mixed>, 1: array<string, string[]>}> $pages
     */
    private function willListAssets(array $pages): void
    {
        $this->searchApi
            ->method('execute')
            ->willReturnOnConsecutiveCalls(...array_map(static fn (array $page): ApiResponse => new ApiResponse($page[0], $page[1]), $pages));
    }

    /**
     * @return array<int, array{0: string, 1: string, 2: ?string}>
     */
    private function storedRows(): array
    {
        return array_map(
            static fn (array $row): array => [(string) $row['id'], (string) $row['remote_id'], $row['legacy_remote_id'] !== null ? (string) $row['legacy_remote_id'] : null],
            $this->connection->fetchAllAssociative('SELECT id, remote_id, legacy_remote_id FROM ngrm_remote_resource ORDER BY id'),
        );
    }

    /**
     * @return array<int, string[]>
     */
    private function report(): array
    {
        return array_map(
            static fn (string $line): array => str_getcsv($line, ',', '"', ''),
            (array) file($this->reportPath, FILE_IGNORE_NEW_LINES),
        );
    }
}
