<?php

declare(strict_types=1);

namespace App\Db;

use PDO;
use PDOStatement;
use Throwable;

/**
 * Thin PDO wrapper for SQLite (ADR-03): journal_mode=DELETE, foreign_keys=ON, busy_timeout=5000.
 *
 * SQL strings are only passed in from src/Repository/* and src/Db/*.
 */
final class Database
{
    public const BUSY_TIMEOUT_MS = 5000;

    private int $depth = 0;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function open(string $path): self
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create database directory: ' . $directory);
        }

        return self::fromDsn('sqlite:' . $path, true);
    }

    public static function memory(): self
    {
        return self::fromDsn('sqlite::memory:', false);
    }

    private static function fromDsn(string $dsn, bool $deleteJournal): self
    {
        $pdo = new PDO($dsn, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $pdo->exec('PRAGMA busy_timeout = ' . self::BUSY_TIMEOUT_MS);
        $pdo->exec('PRAGMA foreign_keys = ON');
        if ($deleteJournal) {
            $pdo->exec('PRAGMA journal_mode = DELETE');
        }

        return new self($pdo);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** Execute one or more statements without parameters (DDL, migrations). */
    public function exec(string $sql): void
    {
        $this->pdo->exec($sql);
    }

    /**
     * @param array<int|string,scalar|null> $params
     * @return int number of affected rows
     */
    public function execute(string $sql, array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    /**
     * @param array<int|string,scalar|null> $params
     * @return list<array<string,mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        /** @var list<array<string,mixed>> $rows */
        $rows = $this->run($sql, $params)->fetchAll();

        return $rows;
    }

    /**
     * @param array<int|string,scalar|null> $params
     * @return array<string,mixed>|null
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();

        return is_array($row) ? $row : null;
    }

    /** @param array<int|string,scalar|null> $params */
    public function fetchValue(string $sql, array $params = []): mixed
    {
        $value = $this->run($sql, $params)->fetchColumn();

        return $value === false ? null : $value;
    }

    public function lastInsertId(): int
    {
        return (int) $this->pdo->lastInsertId();
    }

    public function inTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }

    /**
     * Run $callback atomically. Nested calls use savepoints. The transaction is rolled back
     * if the callback throws, and the exception is rethrown.
     *
     * @template T
     * @param callable(): T $callback
     * @param bool $immediate take the write lock up front (BEGIN IMMEDIATE); only relevant for the outermost call
     * @return T
     */
    public function transaction(callable $callback, bool $immediate = false): mixed
    {
        $level = $this->depth;
        $savepoint = 'orm_sp_' . $level;

        $this->pdo->exec($level === 0 ? ($immediate ? 'BEGIN IMMEDIATE' : 'BEGIN') : 'SAVEPOINT ' . $savepoint);
        $this->depth = $level + 1;

        try {
            $result = $callback();
            $this->depth = $level;
            $this->pdo->exec($level === 0 ? 'COMMIT' : 'RELEASE SAVEPOINT ' . $savepoint);

            return $result;
        } catch (Throwable $e) {
            $this->depth = $level;
            $this->rollback($level, $savepoint);

            throw $e;
        }
    }

    private function rollback(int $level, string $savepoint): void
    {
        try {
            if ($level === 0) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->exec('ROLLBACK');
                }
            } elseif ($this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $this->pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
        } catch (Throwable) {
            // The original exception is more useful than a failed rollback.
        }
    }

    /** @param array<int|string,scalar|null> $params */
    private function run(string $sql, array $params): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return $statement;
    }
}
