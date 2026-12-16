<?php

declare(strict_types=1);

namespace App\Http;

/**
 * One-time messages shown on the next page (e.g. after a redirect). Texts are German and escaped by the layout.
 */
final class Flash
{
    private const KEY = '_flash';

    public function __construct(private readonly Session $session)
    {
    }

    /** @param 'info'|'warning'|'error' $type */
    public function add(string $type, string $message): void
    {
        $messages = $this->session->get(self::KEY, []);
        if (!is_array($messages)) {
            $messages = [];
        }
        $messages[] = ['type' => $type, 'message' => $message];
        $this->session->set(self::KEY, $messages);
    }

    /**
     * Returns and clears all pending messages.
     *
     * @return list<array{type: string, message: string}>
     */
    public function pull(): array
    {
        $raw = $this->session->get(self::KEY, []);
        $this->session->remove(self::KEY);
        $out = [];
        if (is_array($raw)) {
            foreach ($raw as $entry) {
                if (is_array($entry) && is_string($entry['type'] ?? null) && is_string($entry['message'] ?? null)) {
                    $out[] = ['type' => $entry['type'], 'message' => $entry['message']];
                }
            }
        }

        return $out;
    }
}
