<?php

declare(strict_types=1);

namespace Netgen\RemoteMedia\Migrations\Doctrine;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;

/**
 * @internal
 */
trait MySqlOnly
{
    /**
     * `AbstractMySQLPlatform` covers MySQL and MariaDB on DBAL 3.3+ and 4.
     * DBAL 2 has no `AbstractMySQLPlatform`, there all MySQL and MariaDB platforms
     * extend `MySqlPlatform`, which PHP matches to `MySQLPlatform` (class names are case-insensitive).
     */
    private function abortIfNotMySql(): void
    {
        $platform = $this->connection->getDatabasePlatform();

        $this->abortIf(
            !$platform instanceof AbstractMySQLPlatform && !$platform instanceof MySQLPlatform,
            'Migration can only be executed safely on MySQL.',
        );
    }
}
