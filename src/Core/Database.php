<?php

declare(strict_types=1);

namespace Burrow\Core;

use mysqli;
use mysqli_stmt;
use Throwable;

/**
 * A thin wrapper around MySQLi so every query goes through a prepared
 * statement. It is kept deliberately small: anyone reading a repository
 * class can see exactly which SQL runs, with no query builder in the way.
 */
final class Database
{
    private mysqli $connection;

    public function __construct(array $config)
    {
        // Throw exceptions instead of returning false, so a failed query
        // can never be silently ignored further down the page.
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

        $this->connection = new mysqli(
            $config['host'],
            $config['user'],
            $config['password'],
            $config['name'],
            $config['port'] ?? 3306
        );
        $this->connection->set_charset('utf8mb4');
    }

    /**
     * Run a SELECT and return every row as an associative array.
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        $statement = $this->run($sql, $params);
        $result = $statement->get_result();
        $rows = $result === false ? [] : $result->fetch_all(MYSQLI_ASSOC);
        $statement->close();

        return $rows;
    }

    /**
     * Run a SELECT and return the first row, or null when nothing matched.
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $rows = $this->fetchAll($sql, $params);

        return $rows[0] ?? null;
    }

    /**
     * Run a SELECT and return the first column of the first row.
     * Handy for COUNT(*) and "does this exist" checks.
     */
    public function fetchValue(string $sql, array $params = []): mixed
    {
        $row = $this->fetchOne($sql, $params);

        return $row === null ? null : reset($row);
    }

    /**
     * Run an INSERT, UPDATE or DELETE and return how many rows it touched.
     */
    public function execute(string $sql, array $params = []): int
    {
        $statement = $this->run($sql, $params);
        $affectedRows = $statement->affected_rows;
        $statement->close();

        return $affectedRows;
    }

    public function lastInsertId(): int
    {
        return $this->connection->insert_id;
    }

    /**
     * Run several queries as one unit: either all of them are saved or,
     * if anything throws, none of them are.
     */
    public function transaction(callable $work): mixed
    {
        $this->connection->begin_transaction();

        try {
            $result = $work($this);
            $this->connection->commit();

            return $result;
        } catch (Throwable $error) {
            $this->connection->rollback();
            throw $error;
        }
    }

    /**
     * Build a "?, ?, ?" list for IN (...) clauses.
     */
    public static function placeholders(int $count): string
    {
        return implode(', ', array_fill(0, $count, '?'));
    }

    /**
     * Prepare, bind and execute a statement.
     *
     * Types are worked out from the PHP values so callers never have to
     * write "ssi" strings by hand. Integers must be bound as integers or
     * MySQL rejects them in places like LIMIT.
     */
    private function run(string $sql, array $params): mysqli_stmt
    {
        $statement = $this->connection->prepare($sql);

        if ($params !== []) {
            $params = array_values($params);
            $types = '';

            foreach ($params as $value) {
                if (is_int($value) || is_bool($value)) {
                    $types .= 'i';
                } elseif (is_float($value)) {
                    $types .= 'd';
                } else {
                    // Strings and nulls; MySQL stores a bound null as NULL
                    $types .= 's';
                }
            }

            $statement->bind_param($types, ...$params);
        }

        $statement->execute();

        return $statement;
    }
}
