<?php

declare(strict_types=1);

namespace ChamberOrchestra\PaginationBundle\Doctrine\Cursor;

use ChamberOrchestra\PaginationBundle\Exception\InvalidOptionsException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

final class SqlTimeout
{
    /**
     * @template T
     *
     * @param \Closure():T $operation
     *
     * @return T
     */
    public static function run(Connection $connection, mixed $milliseconds, \Closure $operation): mixed
    {
        if (0 === $milliseconds) {
            return $operation();
        }
        if (!\is_int($milliseconds) || $milliseconds < 1 || $milliseconds > 2147483647 || !$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            throw new InvalidOptionsException('A positive statement timeout in milliseconds requires PostgreSQL.');
        }

        // PostgreSQL rolls SET LOCAL back on exception, including at a nested savepoint.
        return $connection->transactional(static function (Connection $db) use ($milliseconds, $operation) {
            $current = $db->fetchOne("SELECT setting FROM pg_settings WHERE name = 'statement_timeout'");
            if (!\is_numeric($current)) {
                throw new \UnexpectedValueException('Could not determine the session statement timeout.');
            }
            $previous = (int) $current;
            if ($previous > 0 && $previous <= $milliseconds) {
                return $operation();
            }
            $db->executeStatement('SET LOCAL statement_timeout = '.$milliseconds);
            $value = $operation();
            $db->executeStatement('SET LOCAL statement_timeout = '.$previous);

            return $value;
        });
    }
}
