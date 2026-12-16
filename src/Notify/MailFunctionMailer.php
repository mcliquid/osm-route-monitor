<?php

declare(strict_types=1);

namespace App\Notify;

/**
 * Sends mail through PHP's mail() (ADR: no SMTP client in the MVP).
 */
final class MailFunctionMailer implements Mailer
{
    public function send(string $to, string $subject, string $body, array $headers): bool
    {
        return mail($to, $subject, $body, $headers);
    }
}
