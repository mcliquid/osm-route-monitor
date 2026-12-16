<?php

declare(strict_types=1);

namespace App\Net;

/**
 * Receives technical alerts raised by the network layer (e.g. "circuit_open", "blocked_403").
 * The mail notifier implements this in SPECIFICATION step 10 and de-duplicates per type and 24 hours.
 */
interface AlertSink
{
    public function alert(string $type, string $text): void;
}
