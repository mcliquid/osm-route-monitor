<?php

declare(strict_types=1);

namespace App\Net;

final class NullAlertSink implements AlertSink
{
    public function alert(string $type, string $text): void
    {
    }
}
