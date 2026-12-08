<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Migrations\Doctrine;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use UnexpectedValueException;

use function array_keys;
use function array_slice;
use function count;
use function implode;
use function sprintf;
use function strlen;

/**
 * Doctrine DBAL 4 has no `array` and `object` types anymore. Folders of remote resources are stored
 * as paths and the other serialized values (tags, metadata, context and crop settings) as JSON.
 *
 * The rows are read when the migration is planned and the changes are queued as SQL statements,
 * so `--dry-run` changes nothing and shows all statements, also with `--write-sql`. Without
 * `--dry-run`, `--write-sql` runs the migration too.
 */
final class Version040100 extends AbstractMigration
{
    use MySqlOnly;

    private const int BATCH_SIZE = 1000;

    private const int MAX_BATCH_BYTES = 1048576;

    private const int MAX_REPORTED_ERRORS = 20;

    private SerializedValueConverter $converter;

    #[\Override]
    public function getDescription(): string
    {
        return 'Store folders of remote resources as paths and the other serialized values as JSON';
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

        $converter = $this->getConverter();

        $this->queueConversion(
            'ngrm_remote_resource',
            [
                'folder' => $converter->folderToPath(...),
                'tags' => $converter->arrayToJson(...),
                'metadata' => $converter->arrayToJson(...),
                'context' => $converter->arrayToJson(...),
            ],
        );

        $this->queueConversion(
            'ngrm_remote_resource_location',
            ['crop_settings' => $converter->cropSettingsToJson(...)],
        );

        $this->addSql(
            <<<'EOT'
            ALTER TABLE ngrm_remote_resource
              MODIFY folder TEXT DEFAULT NULL,
              MODIFY tags JSON DEFAULT NULL,
              MODIFY metadata JSON DEFAULT NULL,
              MODIFY context JSON DEFAULT NULL
            EOT
        );

        $this->addSql('ALTER TABLE ngrm_remote_resource_location MODIFY crop_settings JSON NOT NULL');
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        $this->abortIfNotMySql();

        $converter = $this->getConverter();

        $this->addSql(
            <<<'EOT'
            ALTER TABLE ngrm_remote_resource
              MODIFY folder LONGTEXT DEFAULT NULL COMMENT '(DC2Type:object)',
              MODIFY tags LONGTEXT DEFAULT NULL COMMENT '(DC2Type:array)',
              MODIFY metadata LONGTEXT DEFAULT NULL COMMENT '(DC2Type:array)',
              MODIFY context LONGTEXT DEFAULT NULL COMMENT '(DC2Type:array)'
            EOT
        );

        $this->addSql("ALTER TABLE ngrm_remote_resource_location MODIFY crop_settings LONGTEXT NOT NULL COMMENT '(DC2Type:array)'");

        $this->queueConversion(
            'ngrm_remote_resource',
            [
                'folder' => $converter->pathToFolder(...),
                'tags' => $converter->jsonToArray(...),
                'metadata' => $converter->jsonToArray(...),
                'context' => $converter->jsonToArray(...),
            ],
        );

        $this->queueConversion(
            'ngrm_remote_resource_location',
            ['crop_settings' => static fn (?string $value): string => $converter->jsonToCropSettings($value ?? '[]')],
        );
    }

    private function getConverter(): SerializedValueConverter
    {
        return $this->converter ??= new SerializedValueConverter();
    }

    /**
     * Reads the rows in batches of 1000, converts the values and queues one `UPDATE ... CASE` per
     * column and batch (split at about 1 MB of values). The statements run only after all rows are
     * read, so the migration aborts before anything is changed when a value can't be converted,
     * and lists the rows.
     *
     * @param array<string, callable(?string): ?string> $converters
     */
    private function queueConversion(string $table, array $converters): void
    {
        $columns = array_keys($converters);

        /** @var array<string, array<int, ?string>> $changes */
        $changes = [];
        $errors = [];
        $lastId = 0;

        do {
            $rows = $this->connection->fetchAllAssociative(
                sprintf(
                    'SELECT id, %s FROM %s WHERE id > ? ORDER BY id LIMIT %d',
                    implode(', ', $columns),
                    $table,
                    self::BATCH_SIZE,
                ),
                [$lastId],
            );

            foreach ($rows as $row) {
                $lastId = (int) $row['id'];

                foreach ($converters as $column => $converter) {
                    try {
                        $value = $converter($row[$column]);
                    } catch (UnexpectedValueException $exception) {
                        $errors[] = sprintf('%s.%s, id %d: %s', $table, $column, $lastId, $exception->getMessage());

                        continue;
                    }

                    if ($value !== $row[$column]) {
                        $changes[$column][$lastId] = $value;
                    }
                }
            }

            if (count($errors) === 0) {
                $this->queueChanges($table, $changes);
            }

            $changes = [];
        } while (count($rows) === self::BATCH_SIZE);

        $this->abortIf(
            count($errors) > 0,
            sprintf(
                "%d values of %s can't be converted, nothing is changed:\n%s%s",
                count($errors),
                $table,
                implode("\n", array_slice($errors, 0, self::MAX_REPORTED_ERRORS)),
                count($errors) > self::MAX_REPORTED_ERRORS ? "\n..." : '',
            ),
        );
    }

    /**
     * @param array<string, array<int, ?string>> $changes
     */
    private function queueChanges(string $table, array $changes): void
    {
        foreach ($changes as $column => $values) {
            $batch = [];
            $size = 0;

            foreach ($values as $id => $value) {
                $batch[$id] = $value;
                $size += strlen($value ?? '');

                if (count($batch) === self::BATCH_SIZE || $size >= self::MAX_BATCH_BYTES) {
                    $this->queueUpdate($table, $column, $batch);
                    $batch = [];
                    $size = 0;
                }
            }

            if (count($batch) > 0) {
                $this->queueUpdate($table, $column, $batch);
            }
        }
    }

    /**
     * The values are quoted into the statement, so `--write-sql` writes statements which can be run as they are.
     *
     * @param array<int, ?string> $values
     */
    private function queueUpdate(string $table, string $column, array $values): void
    {
        $cases = '';
        foreach ($values as $id => $value) {
            $cases .= sprintf(' WHEN %d THEN %s', $id, $value !== null ? $this->connection->quote($value) : 'NULL');
        }

        $this->addSql(
            sprintf(
                'UPDATE %s SET %s = CASE id%s END WHERE id IN (%s)',
                $table,
                $column,
                $cases,
                implode(', ', array_keys($values)),
            ),
        );
    }
}
