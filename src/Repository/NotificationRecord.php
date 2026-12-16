<?php

declare(strict_types=1);

namespace App\Repository;

final class NotificationRecord
{
    /** @param array<array-key,mixed> $data */
    public function __construct(
        public readonly int $id,
        public readonly ?int $runId,
        public readonly string $kind,
        public readonly ?string $alertType,
        public readonly string $status,
        public readonly string $subject,
        public readonly string $body,
        public readonly int $attempts,
        public readonly string $createdAt,
        public readonly ?string $sentAt,
        public readonly ?string $errorMessage,
        public readonly array $data,
    ) {
    }

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::int($row, 'id'),
            Row::nullableInt($row, 'run_id'),
            Row::string($row, 'kind'),
            Row::nullableString($row, 'alert_type'),
            Row::string($row, 'status'),
            Row::string($row, 'subject'),
            Row::string($row, 'body'),
            Row::int($row, 'attempts'),
            Row::string($row, 'created_at'),
            Row::nullableString($row, 'sent_at'),
            Row::nullableString($row, 'error_message'),
            Row::json($row, 'data'),
        );
    }
}
