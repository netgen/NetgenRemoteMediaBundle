<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Migrations\Doctrine;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

use function array_map;
use function array_slice;
use function count;
use function implode;
use function sprintf;

/**
 * The remote ID becomes the immutable Cloudinary asset ID. This migration prepares the table for it:
 *
 * - `legacy_remote_id` keeps the remote ID of 3.x (`type|resource_type|public_id`), so old references
 *   (named objects, Twig templates, values stored by other bundles) keep working after the resource is renamed;
 * - `provider_data` holds the `public_id`, `type` and `resource_type` the provider needs for delivery URLs and renames.
 *
 * Both are filled from the current remote ID, no API calls are needed. The remote ID itself is switched to the
 * asset ID by the `netgen:remote_media:cloudinary:backfill_asset_ids` command, or when the resource is stored again.
 */
final class Version040200 extends AbstractMigration
{
    use MySqlOnly;

    private const int MAX_REPORTED_ERRORS = 20;

    /**
     * Characters before the public ID: `type|resource_type|`.
     */
    private const string PREFIX_LENGTH = "CHAR_LENGTH(SUBSTRING_INDEX(remote_id, '|', 2)) + 1";

    private const string LEGACY_REMOTE_ID_INDEX = 'UNIQ_4B1F1DB4679F4F31';

    /**
     * The 3.x remote ID built from the provider data. `JSON_UNQUOTE(JSON_EXTRACT())` instead of `->>`, which MariaDB doesn't support.
     */
    private const string PROVIDER_DATA_REMOTE_ID = "CONCAT_WS('|', JSON_UNQUOTE(JSON_EXTRACT(provider_data, '$.type')), JSON_UNQUOTE(JSON_EXTRACT(provider_data, '$.resource_type')), JSON_UNQUOTE(JSON_EXTRACT(provider_data, '$.public_id')))";

    /**
     * The remote ID a row gets in down(): the one built from the provider data, or the current one.
     */
    private const string DOWN_REMOTE_ID = "IF(JSON_TYPE(JSON_EXTRACT(provider_data, '$.public_id')) = 'STRING', " . self::PROVIDER_DATA_REMOTE_ID . ', remote_id)';

    #[\Override]
    public function getDescription(): string
    {
        return 'Keep the remote IDs of 3.x as legacy remote IDs and store the provider data of remote resources';
    }

    /**
     * MySQL commits the schema changes right away, so the migration can't run in a transaction.
     */
    #[\Override]
    public function isTransactional(): bool
    {
        return false;
    }

    /**
     * The migration can be run again after it failed halfway, eg. when a pod was killed after the columns were added.
     * The columns are added only if they are missing and only the rows without provider data are filled.
     */
    #[\Override]
    public function up(Schema $schema): void
    {
        $this->abortIfNotMySql();

        $columnsExist = $this->hasColumn($schema, 'legacy_remote_id');

        $invalidRows = $this->connection->fetchAllAssociative(
            sprintf(
                "SELECT id, remote_id FROM ngrm_remote_resource WHERE CHAR_LENGTH(remote_id) - CHAR_LENGTH(REPLACE(remote_id, '|', '')) <> 2%s ORDER BY id",
                $columnsExist && $this->hasColumn($schema, 'provider_data') ? ' AND provider_data IS NULL' : '',
            ),
        );

        $this->abortIf(
            count($invalidRows) > 0,
            sprintf(
                "%d remote IDs are not in the \"type|resource_type|public_id\" format, nothing is changed:\n%s%s",
                count($invalidRows),
                implode(
                    "\n",
                    array_map(
                        static fn (array $row): string => sprintf('id %d: %s', $row['id'], $row['remote_id']),
                        array_slice($invalidRows, 0, self::MAX_REPORTED_ERRORS),
                    ),
                ),
                count($invalidRows) > self::MAX_REPORTED_ERRORS ? "\n..." : '',
            ),
        );

        $changes = [];

        if (!$columnsExist) {
            $changes[] = 'ADD legacy_remote_id VARCHAR(768) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL';
        }

        if (!$this->hasColumn($schema, 'provider_data')) {
            $changes[] = 'ADD provider_data JSON DEFAULT NULL';
        }

        if (!$this->hasIndex($schema, self::LEGACY_REMOTE_ID_INDEX)) {
            $changes[] = sprintf('ADD UNIQUE INDEX %s (legacy_remote_id)', self::LEGACY_REMOTE_ID_INDEX);
        }

        if (count($changes) > 0) {
            $this->addSql("ALTER TABLE ngrm_remote_resource\n  " . implode(",\n  ", $changes));
        }

        // Rows filled by an earlier run and rows stored by 4.0 already have the provider data.
        $this->addSql(
            sprintf(
                <<<'EOT'
                UPDATE ngrm_remote_resource SET
                  legacy_remote_id = remote_id,
                  provider_data = JSON_OBJECT(
                    'public_id', SUBSTRING(remote_id, %1$s + 1),
                    'type', SUBSTRING_INDEX(remote_id, '|', 1),
                    'resource_type', SUBSTRING_INDEX(SUBSTRING_INDEX(remote_id, '|', 2), '|', -1)
                  )
                  WHERE provider_data IS NULL
                EOT,
                self::PREFIX_LENGTH,
            ),
        );

        // The signature and the overwrite flag of the upload response are not metadata of the resource.
        $this->addSql(
            <<<'EOT'
            UPDATE ngrm_remote_resource
              SET metadata = JSON_REMOVE(metadata, '$.signature', '$.overwritten')
              WHERE JSON_TYPE(metadata) = 'OBJECT'
            EOT
        );
    }

    /**
     * The remote IDs are built from the provider data again, so resources switched to the asset ID
     * get the 3.x remote ID of their current public ID. The removed metadata is not restored.
     *
     * Two resources can end up with the same remote ID, eg. a `duplicate` of the backfill report. The migration
     * lists them and stops before it changes anything, merge or delete them first.
     */
    #[\Override]
    public function down(Schema $schema): void
    {
        $this->abortIfNotMySql();

        $conflicts = $this->connection->fetchAllAssociative(
            sprintf(
                <<<'EOT'
                SELECT GROUP_CONCAT(id ORDER BY id) AS ids, %1$s AS remote_id
                  FROM ngrm_remote_resource
                  GROUP BY %1$s
                  HAVING COUNT(*) > 1
                  ORDER BY MIN(id)
                EOT,
                self::DOWN_REMOTE_ID,
            ),
        );

        $this->abortIf(
            count($conflicts) > 0,
            sprintf(
                "%d remote IDs of 3.x would belong to more than one resource, nothing is changed:\n%s%s",
                count($conflicts),
                implode(
                    "\n",
                    array_map(
                        static fn (array $row): string => sprintf('ids %s: %s', $row['ids'], $row['remote_id']),
                        array_slice($conflicts, 0, self::MAX_REPORTED_ERRORS),
                    ),
                ),
                count($conflicts) > self::MAX_REPORTED_ERRORS ? "\n..." : '',
            ),
        );

        $this->addSql(
            sprintf(
                <<<'EOT'
                UPDATE ngrm_remote_resource
                  SET remote_id = %s
                  WHERE JSON_TYPE(JSON_EXTRACT(provider_data, '$.public_id')) = 'STRING'
                EOT,
                self::PROVIDER_DATA_REMOTE_ID,
            ),
        );

        $this->addSql(
            sprintf(
                <<<'EOT'
                ALTER TABLE ngrm_remote_resource
                  DROP INDEX %s,
                  DROP legacy_remote_id,
                  DROP provider_data
                EOT,
                self::LEGACY_REMOTE_ID_INDEX,
            ),
        );
    }

    private function hasColumn(Schema $schema, string $column): bool
    {
        return $schema->hasTable('ngrm_remote_resource') && $schema->getTable('ngrm_remote_resource')->hasColumn($column);
    }

    private function hasIndex(Schema $schema, string $index): bool
    {
        return $schema->hasTable('ngrm_remote_resource') && $schema->getTable('ngrm_remote_resource')->hasIndex($index);
    }
}
