<?php

declare(strict_types=1);

namespace App\Db;

use App\Support\Clock;
use App\Support\Time;
use RuntimeException;

/**
 * Applies migrations/NNN_name.sql in order. Applied versions live in schema_migrations.
 *
 * Each migration runs in its own BEGIN IMMEDIATE transaction, which also serialises concurrent
 * requests (a lock table cannot be used before the first migration has created it). The set of
 * applied versions is re-read inside the transaction, so running twice is a no-op.
 */
final class Migrator
{
    public function __construct(
        private readonly Database $db,
        private readonly string $directory,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return list<int> versions applied by this call
     */
    public function migrate(): array
    {
        $files = $this->discover();
        if (array_diff_key($files, array_flip($this->appliedVersions())) === []) {
            return [];
        }

        $applied = [];
        foreach ($files as $version => $path) {
            $done = $this->db->transaction(function () use ($version, $path): bool {
                if (in_array($version, $this->appliedVersions(), true)) {
                    return false;
                }
                $sql = file_get_contents($path);
                if ($sql === false || trim($sql) === '') {
                    throw new RuntimeException('Cannot read migration: ' . basename($path));
                }
                $this->db->exec($sql);
                $this->db->execute(
                    'INSERT INTO schema_migrations (version, applied_at) VALUES (?, ?)',
                    [$version, Time::iso($this->clock->now())],
                );

                return true;
            }, immediate: true);
            if ($done) {
                $applied[] = $version;
            }
        }

        return $applied;
    }

    /**
     * @return array<int,string> version => absolute path, ascending
     */
    private function discover(): array
    {
        $paths = glob(rtrim($this->directory, '/\\') . '/*.sql');
        if ($paths === false || $paths === []) {
            throw new RuntimeException('No migrations found in ' . $this->directory);
        }
        sort($paths);

        $files = [];
        foreach ($paths as $path) {
            if (preg_match('/^(\d{3,})_[a-z0-9_]+\.sql$/', basename($path), $m) !== 1) {
                throw new RuntimeException('Invalid migration file name: ' . basename($path));
            }
            $version = (int) $m[1];
            if (isset($files[$version])) {
                throw new RuntimeException('Duplicate migration version: ' . $version);
            }
            $files[$version] = $path;
        }
        ksort($files);

        return $files;
    }

    /** @return list<int> */
    private function appliedVersions(): array
    {
        $exists = $this->db->fetchValue(
            "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'schema_migrations'",
        );
        if ($exists === null) {
            return [];
        }

        return array_map(
            static fn (array $row): int => (int) $row['version'],
            $this->db->fetchAll('SELECT version FROM schema_migrations ORDER BY version'),
        );
    }
}
