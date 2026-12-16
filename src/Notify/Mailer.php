<?php

declare(strict_types=1);

namespace App\Notify;

interface Mailer
{
    /**
     * @param string $subject already MIME-encoded
     * @param array<string,string> $headers values without line breaks
     */
    public function send(string $to, string $subject, string $body, array $headers): bool;
}
