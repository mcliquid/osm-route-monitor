<?php

declare(strict_types=1);

namespace App\Notify;

use App\Net\AlertSink;
use Closure;

/**
 * Turns alerts of the network layer into technical_alert mails. The notifier is resolved lazily because it is
 * created after the network services it receives alerts from.
 */
final class NotifierAlertSink implements AlertSink
{
    /** @param Closure(): Notifier $notifier */
    public function __construct(private readonly Closure $notifier)
    {
    }

    public function alert(string $type, string $text): void
    {
        ($this->notifier)()->queueTechnicalAlert($type, $text);
    }
}
