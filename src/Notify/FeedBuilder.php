<?php

declare(strict_types=1);

namespace App\Notify;

use App\Compare\DeviationClassifier;
use App\Finding\FindingStateMachine;
use App\Repository\FindingRepository;
use App\Support\Time;

/**
 * RSS 2.0 feed of the latest finding events (SPECIFICATION section 12.2).
 */
final class FeedBuilder
{
    public const TYPES = ['detected', 'changed', 'reopened', 'resolved'];
    public const LIMIT = 50;

    private const TYPE_LABELS = ['detected' => 'Neu', 'changed' => 'Geändert', 'reopened' => 'Wieder aufgetreten', 'resolved' => 'Behoben'];

    public function __construct(
        private readonly FindingRepository $findings,
        private readonly string $baseUrl,
        private readonly bool $includeGeometryShift,
    ) {
    }

    /** @return array{xml:string,etag:string,last_modified:?string} */
    public function build(): array
    {
        $entries = $this->findings->feedEvents(self::TYPES, $this->includeGeometryShift, self::LIMIT);
        $base = rtrim($this->baseUrl, '/');
        $newest = $entries[0]['event']->at ?? null;

        $items = [];
        foreach ($entries as $entry) {
            $event = $entry['event'];
            $finding = $entry['finding'];
            $title = sprintf('%s: %s – %s', self::TYPE_LABELS[$event->type] ?? $event->type, Notifier::oneLine($entry['route_name']), Notifier::oneLine($finding->title));
            $description = sprintf(
                '%s. Route: %s. Bereich: %s. Zustand: %s. Schweregrad: %s.',
                self::TYPE_LABELS[$event->type] ?? $event->type,
                Notifier::oneLine($entry['route_name']),
                DeviationClassifier::kmRange($finding->refFromM, $finding->refToM),
                FindingStateMachine::stateLabel($finding->state),
                $finding->severity === 'major' ? 'wesentlich' : 'gering',
            );
            $link = $base . '/findings/' . $finding->id;
            $items[] = "  <item>\n"
                . '    <title>' . self::x($title) . "</title>\n"
                . '    <link>' . self::x($link) . "</link>\n"
                . '    <guid isPermaLink="false">orm-event-' . $event->id . "</guid>\n"
                . '    <pubDate>' . self::x(Time::parse($event->at)->format(DATE_RSS)) . "</pubDate>\n"
                . '    <description>' . self::x($description) . "</description>\n"
                . "  </item>\n";
        }

        $lastBuild = $newest === null ? null : Time::parse($newest)->format(DATE_RSS);
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<rss version="2.0">' . "\n"
            . "<channel>\n"
            . "  <title>OSM Route Monitor</title>\n"
            . '  <link>' . self::x($base . '/findings') . "</link>\n"
            . "  <description>Neue, geänderte und behobene Abweichungen der überwachten Routen</description>\n"
            . "  <language>de</language>\n"
            . ($lastBuild === null ? '' : '  <lastBuildDate>' . self::x($lastBuild) . "</lastBuildDate>\n")
            . implode('', $items)
            . "</channel>\n</rss>\n";

        return [
            'xml' => $xml,
            'etag' => '"' . substr(hash('sha256', $xml), 0, 32) . '"',
            'last_modified' => $newest === null ? null : Time::parse($newest)->format('D, d M Y H:i:s') . ' GMT',
        ];
    }

    private static function x(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
