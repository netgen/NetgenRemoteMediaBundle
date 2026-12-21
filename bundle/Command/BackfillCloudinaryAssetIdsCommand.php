<?php

declare(strict_types=1);

namespace Netgen\Bundle\RemoteMediaBundle\Command;

use Cloudinary\Api\ApiResponse;
use Cloudinary\Api\Exception\RateLimited;
use Cloudinary\Api\Search\SearchApi;
use Cloudinary\Configuration\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Netgen\RemoteMedia\Core\Provider\Cloudinary\CloudinaryRemoteId;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function array_chunk;
use function array_column;
use function array_count_values;
use function array_fill;
use function array_flip;
use function array_key_exists;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function date;
use function fclose;
use function fopen;
use function fputcsv;
use function implode;
use function is_resource;
use function json_encode;
use function max;
use function sleep;
use function sprintf;
use function time;

use const JSON_THROW_ON_ERROR;

/**
 * Switches the remote IDs of resources stored before 4.0 (`type|resource_type|public_id`) to the asset IDs.
 *
 * All assets of the account are listed with the Search API (500 per request, the requests count against the
 * Admin API rate limit) and matched to the stored resources by the type, the resource type and the public ID.
 * The legacy remote ID column keeps the old remote IDs, so old references keep working.
 *
 * The command only reports without --force. It handles only resources which still have the remote ID of 3.x,
 * so it can be run again, for example after the rate limit was reached.
 */
#[AsCommand(
    name: 'netgen:remote_media:cloudinary:backfill_asset_ids',
    description: 'Switches the remote IDs of resources stored before 4.0 to Cloudinary asset IDs. WARNING: this consumes Admin API rate limits.',
)]
final class BackfillCloudinaryAssetIdsCommand extends Command
{
    private const int PAGE_SIZE = 500;

    private const int WRITE_BATCH_SIZE = 500;

    private const string STATUS_MATCHED = 'matched';

    private const string STATUS_DUPLICATE = 'duplicate';

    private const string STATUS_CANDIDATE = 'candidate';

    private const string STATUS_MISSING = 'missing';

    private const string STATUS_DELETED = 'deleted';

    private const int MAX_RATE_LIMITED_RETRIES = 3;

    /**
     * Seconds to wait after a rate limited request when the reset time of the limit is not known.
     */
    private const int RATE_LIMITED_WAIT = 60;

    private readonly Connection $connection;

    private SearchApi $searchApi;

    /** @var callable(int): void */
    private $sleep;

    public function __construct(
        EntityManagerInterface $entityManager,
        Configuration $configuration,
    ) {
        $this->connection = $entityManager->getConnection();
        $this->searchApi = new SearchApi($configuration);
        $this->sleep = static function (int $seconds): void {
            sleep($seconds);
        };

        parent::__construct();
    }

    /**
     * @internal for tests
     *
     * @param (callable(int): void)|null $sleep
     */
    public function setSearchApi(SearchApi $searchApi, ?callable $sleep = null): void
    {
        $this->searchApi = $searchApi;
        $this->sleep = $sleep ?? $this->sleep;
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addOption('force', null, InputOption::VALUE_NONE, 'Write the asset IDs. Without it the command only writes the report.')
            ->addOption('delete-missing', null, InputOption::VALUE_NONE, 'With --force, delete resources which are not on Cloudinary anymore and have no locations. Resources with a possible match by MD5 are kept. Nothing is deleted if fewer assets were listed than the Search API counted.')
            ->addOption('report', null, InputOption::VALUE_REQUIRED, 'Path of the CSV report', sprintf('ngrm_asset_id_backfill_%s.csv', date('Ymd_His')))
            ->addOption('min-remaining', null, InputOption::VALUE_REQUIRED, 'Wait for the rate limit to reset when fewer Admin API requests than this remain', '20');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $force = (bool) $input->getOption('force');
        $deleteMissing = (bool) $input->getOption('delete-missing');
        $minRemaining = (int) $input->getOption('min-remaining');

        if ($deleteMissing && !$force) {
            $io->error('--delete-missing needs --force.');

            return Command::INVALID;
        }

        $rows = $this->loadNotMigratedRows();

        if (count($rows) === 0) {
            $io->success('All resources have asset IDs.');

            return Command::SUCCESS;
        }

        // The report is opened first, so a wrong path fails before any Admin API request is spent.
        $reportPath = (string) $input->getOption('report');
        $report = $this->openReport($reportPath);

        $io->writeln(sprintf('%d resources have the remote ID of 3.x. Listing the assets on Cloudinary...', count($rows)));

        [$assetIds, $candidates, $complete] = $this->matchAssets($rows, $minRemaining, $io);

        $results = $this->classify($rows, $assetIds, $candidates);

        try {
            if ($force) {
                $this->writeAssetIds($results);
            }

            if ($deleteMissing && !$complete) {
                $io->warning('Fewer assets were listed than the Search API counted, the missing resources are not deleted. Run the command again later.');
            } elseif ($deleteMissing) {
                $this->deleteMissing($results);
            }
        } finally {
            $this->writeReport($report, $results);
        }

        $statusCounts = array_count_values(array_column($results, 'status'));
        $io->table(
            ['Status', 'Resources'],
            [
                [self::STATUS_MATCHED, $statusCounts[self::STATUS_MATCHED] ?? 0],
                [self::STATUS_DUPLICATE, $statusCounts[self::STATUS_DUPLICATE] ?? 0],
                [self::STATUS_CANDIDATE, $statusCounts[self::STATUS_CANDIDATE] ?? 0],
                [self::STATUS_MISSING, $statusCounts[self::STATUS_MISSING] ?? 0],
                [self::STATUS_DELETED, $statusCounts[self::STATUS_DELETED] ?? 0],
            ],
        );

        $io->writeln(sprintf('The report is written to %s.', $reportPath));

        if (!$force) {
            $io->note('Nothing was changed, run the command with --force to write the asset IDs.');
        }

        return Command::SUCCESS;
    }

    /**
     * @return array<string, array{id: int, legacy_remote_id: string, md5: string, locations: int}>
     */
    private function loadNotMigratedRows(): array
    {
        $result = $this->connection->fetchAllAssociative(
            <<<'EOT'
            SELECT r.id, r.remote_id, r.md5, COUNT(l.id) AS locations
              FROM ngrm_remote_resource r
              LEFT JOIN ngrm_remote_resource_location l ON l.remote_resource_id = r.id
              WHERE r.remote_id LIKE '%|%'
              GROUP BY r.id, r.remote_id, r.md5
              ORDER BY r.id
            EOT,
        );

        $rows = [];
        foreach ($result as $row) {
            $rows[(string) $row['remote_id']] = [
                'id' => (int) $row['id'],
                'legacy_remote_id' => (string) $row['remote_id'],
                'md5' => (string) $row['md5'],
                'locations' => (int) $row['locations'],
            ];
        }

        return $rows;
    }

    /**
     * @param array<string, array{id: int, legacy_remote_id: string, md5: string, locations: int}> $rows
     *
     * @return array{0: array<string, string>, 1: array<string, string[]>, 2: bool} Asset IDs by the legacy remote ID,
     *                                                                                public IDs of assets by MD5 of not matched rows,
     *                                                                                whether all assets the Search API counted were listed
     */
    private function matchAssets(array $rows, int $minRemaining, SymfonyStyle $io): array
    {
        $md5s = [];
        foreach ($rows as $row) {
            $md5s[$row['md5']] = true;
        }

        $assetIds = [];
        $assetsByMd5 = [];
        $nextCursor = null;
        $listed = 0;
        $totalCount = null;
        $lastResponse = null;

        $this->searchApi
            ->expression('')
            ->fields(['asset_id', 'public_id', 'type', 'resource_type', 'etag'])
            ->maxResults(self::PAGE_SIZE);

        do {
            if ($nextCursor !== null) {
                $this->searchApi->nextCursor($nextCursor);
            }

            $response = $this->executeSearch($lastResponse, $io);
            $lastResponse = $response;
            $totalCount ??= isset($response['total_count']) ? (int) $response['total_count'] : null;

            foreach ($response['resources'] ?? [] as $asset) {
                $remoteId = CloudinaryRemoteId::fromCloudinaryData($asset);

                if (array_key_exists($remoteId->getLegacyRemoteId(), $rows)) {
                    $assetIds[$remoteId->getLegacyRemoteId()] = (string) $asset['asset_id'];
                }

                if (($asset['etag'] ?? null) !== null && array_key_exists($asset['etag'], $md5s)) {
                    $assetsByMd5[$asset['etag']][] = $remoteId->getLegacyRemoteId();
                }
            }

            $listed += count($response['resources'] ?? []);
            $io->writeln(sprintf('  %d assets listed, %d resources matched', $listed, count($assetIds)), OutputInterface::VERBOSITY_VERBOSE);

            $nextCursor = $response['next_cursor'] ?? null;

            if ($nextCursor !== null) {
                $this->waitForRateLimit($response, $minRemaining, $io);
            }
        } while ($nextCursor !== null);

        $io->writeln(sprintf('%d assets listed, %d resources matched.', $listed, count($assetIds)));

        return [$assetIds, $assetsByMd5, $totalCount !== null && $listed >= $totalCount];
    }

    /**
     * Other clients use the same Admin API rate limit, so the limit can be reached even though the command waits
     * when it gets low. The request is repeated after the limit resets.
     */
    private function executeSearch(?ApiResponse $lastResponse, SymfonyStyle $io): ApiResponse
    {
        for ($attempt = 1;; ++$attempt) {
            try {
                return $this->searchApi->execute();
            } catch (RateLimited $exception) {
                if ($attempt > self::MAX_RATE_LIMITED_RETRIES) {
                    throw $exception;
                }

                $resetAt = $lastResponse instanceof ApiResponse && $lastResponse->rateLimitResetAt !== false ? $lastResponse->rateLimitResetAt : 0;
                $seconds = max(self::RATE_LIMITED_WAIT, $resetAt - time() + 1);

                $io->writeln(sprintf('The Admin API rate limit is reached, waiting %d seconds...', $seconds));

                ($this->sleep)($seconds);
            }
        }
    }

    private function waitForRateLimit(ApiResponse $response, int $minRemaining, SymfonyStyle $io): void
    {
        if ($response->rateLimitAllowed === 0 || $response->rateLimitRemaining >= $minRemaining) {
            return;
        }

        $seconds = max(1, ($response->rateLimitResetAt !== false ? $response->rateLimitResetAt : time()) - time() + 1);

        $io->writeln(sprintf('%d Admin API requests remain, waiting %d seconds for the rate limit to reset...', $response->rateLimitRemaining, $seconds));

        ($this->sleep)($seconds);
    }

    /**
     * @param array<string, array{id: int, legacy_remote_id: string, md5: string, locations: int}> $rows
     * @param array<string, string> $assetIds
     * @param array<string, string[]> $assetsByMd5
     *
     * @return array<int, array{id: int, legacy_remote_id: string, locations: int, status: string, asset_id: ?string, note: string}>
     */
    private function classify(array $rows, array $assetIds, array $assetsByMd5): array
    {
        $usedAssetIds = $this->loadUsedAssetIds($assetIds);

        $results = [];
        foreach ($rows as $legacyRemoteId => $row) {
            $result = [
                'id' => $row['id'],
                'legacy_remote_id' => $legacyRemoteId,
                'locations' => $row['locations'],
                'status' => self::STATUS_MISSING,
                'asset_id' => null,
                'note' => '',
            ];

            $assetId = $assetIds[$legacyRemoteId] ?? null;

            if ($assetId !== null && array_key_exists($assetId, $usedAssetIds)) {
                $result['status'] = self::STATUS_DUPLICATE;
                $result['asset_id'] = $assetId;
                $result['note'] = sprintf('The asset ID is the remote ID of the resource with ID %d.', $usedAssetIds[$assetId]);
            } elseif ($assetId !== null) {
                $result['status'] = self::STATUS_MATCHED;
                $result['asset_id'] = $assetId;
                $usedAssetIds[$assetId] = $row['id'];
            } elseif (count($assetsByMd5[$row['md5']] ?? []) > 0) {
                $result['status'] = self::STATUS_CANDIDATE;
                $result['note'] = 'Assets with the same MD5: ' . implode(', ', $assetsByMd5[$row['md5']]);
            }

            $results[] = $result;
        }

        return $results;
    }

    /**
     * @param array<string, string> $assetIds
     *
     * @return array<string, int> IDs of the resources which have the asset IDs as the remote ID already
     */
    private function loadUsedAssetIds(array $assetIds): array
    {
        $usedAssetIds = [];

        foreach (array_chunk(array_values(array_unique($assetIds)), 1000) as $batch) {
            $result = $this->connection->fetchAllAssociative(
                sprintf('SELECT id, remote_id FROM ngrm_remote_resource WHERE remote_id IN (%s)', $this->placeholders($batch)),
                $batch,
            );

            foreach ($result as $row) {
                $usedAssetIds[(string) $row['remote_id']] = (int) $row['id'];
            }
        }

        return $usedAssetIds;
    }

    /**
     * @param array<int, array{id: int, legacy_remote_id: string, locations: int, status: string, asset_id: ?string, note: string}> $results
     */
    private function writeAssetIds(array $results): void
    {
        $matched = [];
        foreach ($results as $result) {
            if ($result['status'] === self::STATUS_MATCHED) {
                $matched[] = $result;
            }
        }

        foreach (array_chunk($matched, self::WRITE_BATCH_SIZE) as $batch) {
            $takenLegacyRemoteIds = $this->loadTakenLegacyRemoteIds($batch);

            $this->connection->transactional(
                static function (Connection $connection) use ($batch, $takenLegacyRemoteIds): void {
                    foreach ($batch as $result) {
                        // Rows stored by 3.x after the migration (eg. during a rolling deploy) have neither the
                        // legacy remote ID nor the provider data. The legacy remote ID is kept only if no other
                        // resource has it already. The provider data is always built from the remote ID, which
                        // matched the asset: a rename handled by 3.x changes the remote ID only.
                        $legacyRemoteId = array_key_exists($result['legacy_remote_id'], $takenLegacyRemoteIds)
                            && $takenLegacyRemoteIds[$result['legacy_remote_id']] !== $result['id']
                                ? null
                                : $result['legacy_remote_id'];

                        $connection->executeStatement(
                            'UPDATE ngrm_remote_resource SET legacy_remote_id = COALESCE(legacy_remote_id, ?), provider_data = ?, remote_id = ? WHERE id = ? AND remote_id = ?',
                            [
                                $legacyRemoteId,
                                json_encode(CloudinaryRemoteId::fromRemoteId($result['legacy_remote_id'])->getProviderData(), JSON_THROW_ON_ERROR),
                                $result['asset_id'],
                                $result['id'],
                                $result['legacy_remote_id'],
                            ],
                        );
                    }
                },
            );
        }
    }

    /**
     * @param array<int, array{id: int, legacy_remote_id: string, locations: int, status: string, asset_id: ?string, note: string}> $results
     *
     * @return array<string, int> IDs of the resources by the legacy remote IDs they have
     */
    private function loadTakenLegacyRemoteIds(array $results): array
    {
        $legacyRemoteIds = array_column($results, 'legacy_remote_id');

        $taken = [];
        foreach ($this->connection->fetchAllAssociative(
            sprintf('SELECT id, legacy_remote_id FROM ngrm_remote_resource WHERE legacy_remote_id IN (%s)', $this->placeholders($legacyRemoteIds)),
            $legacyRemoteIds,
        ) as $row) {
            $taken[(string) $row['legacy_remote_id']] = (int) $row['id'];
        }

        return $taken;
    }

    /**
     * Resources with locations and resources with a possible match by MD5 are kept.
     *
     * @param array<int, array{id: int, legacy_remote_id: string, locations: int, status: string, asset_id: ?string, note: string}> $results
     */
    private function deleteMissing(array &$results): void
    {
        $ids = [];
        foreach ($results as $index => $result) {
            if ($result['status'] === self::STATUS_MISSING && $result['locations'] === 0) {
                $ids[$index] = $result['id'];
            }
        }

        foreach (array_chunk($ids, self::WRITE_BATCH_SIZE, true) as $batch) {
            $this->connection->executeStatement(
                sprintf(
                    <<<'EOT'
                    DELETE FROM ngrm_remote_resource
                      WHERE id IN (%s)
                      AND remote_id LIKE '%%|%%'
                      AND NOT EXISTS (SELECT 1 FROM ngrm_remote_resource_location l WHERE l.remote_resource_id = ngrm_remote_resource.id)
                    EOT,
                    $this->placeholders($batch),
                ),
                array_values($batch),
            );

            // A resource which got a location or its asset ID meanwhile is kept.
            $kept = array_flip(
                array_map(
                    'intval',
                    $this->connection->fetchFirstColumn(
                        sprintf('SELECT id FROM ngrm_remote_resource WHERE id IN (%s)', $this->placeholders($batch)),
                        array_values($batch),
                    ),
                ),
            );

            foreach ($batch as $index => $id) {
                if (!array_key_exists($id, $kept)) {
                    $results[$index]['status'] = self::STATUS_DELETED;
                }
            }
        }
    }

    /**
     * Array parameters differ between DBAL versions, so the placeholders are listed.
     *
     * @param mixed[] $values
     */
    private function placeholders(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }

    /**
     * @return resource
     */
    private function openReport(string $path)
    {
        $handle = @fopen($path, 'w');

        if (!is_resource($handle)) {
            throw new RuntimeException(sprintf('The report can\'t be written to "%s".', $path));
        }

        return $handle;
    }

    /**
     * @param resource $handle
     * @param array<int, array{id: int, legacy_remote_id: string, locations: int, status: string, asset_id: ?string, note: string}> $results
     */
    private function writeReport($handle, array $results): void
    {
        fputcsv($handle, ['id', 'legacy_remote_id', 'status', 'asset_id', 'locations', 'note'], ',', '"', '');

        foreach ($results as $result) {
            fputcsv(
                $handle,
                [$result['id'], $result['legacy_remote_id'], $result['status'], $result['asset_id'] ?? '', $result['locations'], $result['note']],
                ',',
                '"',
                '',
            );
        }

        fclose($handle);
    }
}
