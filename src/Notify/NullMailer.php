<?php

declare(strict_types=1);

namespace App\Notify;

final class NullMailer implements Mailer
{
    public function send(string $to, string $subject, string $body, array $headers): bool
    {
        return true;
    }
}
