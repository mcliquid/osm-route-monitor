<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Net\AlertSink;

final class RecordingAlertSink implements AlertSink
{
    /** @var list<array{type:string,text:string}> */
    public array $alerts = [];

    public function alert(string $type, string $text): void
    {
        $this->alerts[] = ['type' => $type, 'text' => $text];
    }

    /** @return list<string> */
    public function types(): array
    {
        return array_column($this->alerts, 'type');
    }
}
