<?php

declare(strict_types=1);

namespace App\Notify;

/**
 * Mailer that records sends instead of delivering them. Used in production when mail.enabled is false
 * only via Null behaviour — tests inject this explicitly.
 */
final class RecordingMailer implements Mailer
{
    /** @var list<array{to:string,subject:string,body:string,headers:array<string,string>}> */
    public array $sent = [];

    public bool $fail = false;

    public function send(string $to, string $subject, string $body, array $headers): bool
    {
        if ($this->fail) {
            return false;
        }
        $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body, 'headers' => $headers];

        return true;
    }
}
