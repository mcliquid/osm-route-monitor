<?php

declare(strict_types=1);

namespace App\Repository;

use App\Db\Database;

/**
 * Mail outbox (table notifications).
 */
final class NotificationRepository
{
    public const MAX_ATTEMPTS = 3;

    public function __construct(private readonly Database $db)
    {
    }

    /** @param array<array-key,mixed> $data */
    public function insert(?int $runId, string $kind, ?string $alertType, string $subject, string $body, array $data, string $nowIso): int
    {
        $this->db->execute(
            "INSERT INTO notifications (run_id, kind, alert_type, status, subject, body, data, created_at) VALUES (?, ?, ?, 'pending', ?, ?, ?, ?)",
            [$runId, $kind, $alertType, $subject, $body, Row::encode($data), $nowIso],
        );

        return $this->db->lastInsertId();
    }

    public function existsForRun(int $runId): bool
    {
        return $this->db->fetchValue("SELECT 1 FROM notifications WHERE run_id = ? AND kind = 'run_summary' LIMIT 1", [$runId]) !== null;
    }

    public function alertSince(string $alertType, string $sinceIso): bool
    {
        return $this->db->fetchValue(
            "SELECT 1 FROM notifications WHERE kind = 'technical_alert' AND alert_type = ? AND created_at >= ? LIMIT 1",
            [$alertType, $sinceIso],
        ) !== null;
    }

    /** @return list<NotificationRecord> pending, or failed with attempts left; oldest first */
    public function sendable(int $limit): array
    {
        return array_map(
            static fn (array $row): NotificationRecord => NotificationRecord::fromRow($row),
            $this->db->fetchAll(
                "SELECT * FROM notifications WHERE status = 'pending' OR (status = 'failed' AND attempts < ?) ORDER BY id LIMIT " . max(1, $limit),
                [self::MAX_ATTEMPTS],
            ),
        );
    }

    public function markSent(int $id, int $attempts, string $nowIso): void
    {
        $this->db->execute("UPDATE notifications SET status = 'sent', attempts = ?, sent_at = ?, error_message = NULL WHERE id = ?", [$attempts, $nowIso, $id]);
    }

    public function markFailed(int $id, int $attempts, string $error): void
    {
        $this->db->execute("UPDATE notifications SET status = 'failed', attempts = ?, error_message = ? WHERE id = ?", [$attempts, mb_substr($error, 0, 500), $id]);
    }

    public function markSuppressed(int $id): void
    {
        $this->db->execute("UPDATE notifications SET status = 'suppressed', error_message = 'Tageslimit für Mails erreicht' WHERE id = ?", [$id]);
    }

    /** Mails sent on a UTC day ("YYYY-MM-DD"). */
    public function sentOn(string $day): int
    {
        return (int) $this->db->fetchValue("SELECT COUNT(*) FROM notifications WHERE status = 'sent' AND substr(sent_at, 1, 10) = ?", [$day]);
    }

    public function suppressedSince(string $sinceIso): int
    {
        return (int) $this->db->fetchValue("SELECT COUNT(*) FROM notifications WHERE status = 'suppressed' AND created_at >= ?", [$sinceIso]);
    }

    /** @return list<NotificationRecord> newest first */
    public function recent(int $limit = 20): array
    {
        return array_map(
            static fn (array $row): NotificationRecord => NotificationRecord::fromRow($row),
            $this->db->fetchAll('SELECT * FROM notifications ORDER BY id DESC LIMIT ' . max(1, $limit)),
        );
    }
}
