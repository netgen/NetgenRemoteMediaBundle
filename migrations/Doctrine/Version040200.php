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

    #[\Override]
    public function up(Schema $schema): void
    {
        $this->abortIfNotMySql();

        $invalidRows = $this->connection->fetchAllAssociative(
            "SELECT id, remote_id FROM ngrm_remote_resource WHERE CHAR_LENGTH(remote_id) - CHAR_LENGTH(REPLACE(remote_id, '|', '')) <> 2 ORDER BY id",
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

        $this->addSql(
            <<<'EOT'
            ALTER TABLE ngrm_remote_resource
              ADD legacy_remote_id VARCHAR(768) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
              ADD provider_data JSON DEFAULT NULL,
              ADD UNIQUE INDEX UNIQ_4B1F1DB4679F4F31 (legacy_remote_id)
            EOT
        );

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
     */
    #[\Override]
    public function down(Schema $schema): void
    {
        $this->abortIfNotMySql();

        $this->addSql(
            <<<'EOT'
            UPDATE ngrm_remote_resource
              SET remote_id = CONCAT_WS('|', provider_data->>'$.type', provider_data->>'$.resource_type', provider_data->>'$.public_id')
              WHERE JSON_TYPE(provider_data->'$.public_id') = 'STRING'
            EOT
        );

        $this->addSql(
            <<<'EOT'
            ALTER TABLE ngrm_remote_resource
              DROP INDEX UNIQ_4B1F1DB4679F4F31,
              DROP legacy_remote_id,
              DROP provider_data
            EOT
        );
    }
}
