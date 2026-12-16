<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Notify\Mailer;

/**
 * Captures outbound mail for assertions; can fail on demand.
 */
final class RecordingMailer implements Mailer
{
    /** @var list<array{to:string,subject:string,body:string,headers:array<string,string>}> */
    public array $sent = [];

    public bool $succeed = true;

    public function send(string $to, string $subject, string $body, array $headers): bool
    {
        $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body, 'headers' => $headers];

        return $this->succeed;
    }

    public function count(): int
    {
        return count($this->sent);
    }
}
