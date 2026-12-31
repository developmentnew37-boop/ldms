<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Splits realtime payloads so each Reverb request stays under its size cap.
 */
class BroadcastPayloadSplitter
{
    /**
     * Leave room for HTTP headers and the Pusher query string under Reverb's request cap.
     */
    private const REQUEST_OVERHEAD_BYTES = 3000;

    private const MAX_ERROR_LENGTH = 300;

    private int $limit;

    private int $envelopeBytes;

    private string $eventName;

    /**
     * @param  Closure(list<array<string, mixed>>): object  $makeEvent
     */
    public function __construct(Closure $makeEvent)
    {
        $this->limit = max(1000, (int) config('reverb.servers.reverb.max_request_size', 10_000) - self::REQUEST_OVERHEAD_BYTES);

        $event = $makeEvent([]);
        $this->eventName = (string) $event->broadcastAs();
        $this->envelopeBytes = strlen(json_encode([
            'name' => $this->eventName,
            'data' => json_encode($event->broadcastWith(), JSON_THROW_ON_ERROR),
            'channels' => array_map(fn ($channel): string => (string) $channel, $event->broadcastOn()),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<list<array<string, mixed>>>
     */
    public function split(array $items): array
    {
        $chunks = [];
        $current = [];
        $currentBytes = $this->envelopeBytes;

        foreach ($items as $item) {
            foreach ($this->pieces($item) as [$piece, $bytes]) {
                if ($current !== [] && $currentBytes + $bytes > $this->limit) {
                    $chunks[] = $current;
                    $current = [];
                    $currentBytes = $this->envelopeBytes;
                }

                $current[] = $piece;
                $currentBytes += $bytes;
            }
        }

        if ($current !== []) {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return list<array{0: array<string, mixed>, 1: int}>
     */
    private function pieces(array $item): array
    {
        $item = $this->shortenErrors($item);
        $bytes = $this->measure($item);

        if ($this->fits($bytes)) {
            return [[$item, $bytes]];
        }

        $domains = $item['remote_delete']['domains'] ?? null;

        if (is_array($domains) && $domains !== []) {
            $base = $item;
            $base['remote_delete']['domains'] = [];
            $baseBytes = $this->measure($base);

            if ($this->fits($baseBytes)) {
                return $this->splitDomains($base, $baseBytes, $domains);
            }
        }

        $this->logSkipped($item, $bytes);

        return [];
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  list<array<string, mixed>>  $domains
     * @return list<array{0: array<string, mixed>, 1: int}>
     */
    private function splitDomains(array $base, int $baseBytes, array $domains): array
    {
        $pieces = [];
        $current = $base;
        $currentBytes = $baseBytes;

        foreach ($domains as $domain) {
            $bytes = $this->measure($domain);

            if (! $this->fits($baseBytes + $bytes)) {
                $this->logSkipped($domain, $bytes);

                continue;
            }

            if ($current['remote_delete']['domains'] !== [] && ! $this->fits($currentBytes + $bytes)) {
                $pieces[] = [$current, $currentBytes];
                $current = $base;
                $currentBytes = $baseBytes;
            }

            $current['remote_delete']['domains'][] = $domain;
            $currentBytes += $bytes;
        }

        $pieces[] = [$current, $currentBytes];

        return $pieces;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function shortenErrors(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->shortenErrors($value);
            } elseif (is_string($value) && is_string($key) && ($key === 'error' || str_ends_with($key, '_error'))
                && mb_strlen($value) > self::MAX_ERROR_LENGTH) {
                $data[$key] = Str::limit($value, self::MAX_ERROR_LENGTH);
            }
        }

        return $data;
    }

    /**
     * Bytes an element adds once its JSON is embedded as a string in the request body.
     *
     * @param  array<array-key, mixed>  $element
     */
    private function measure(array $element): int
    {
        $encoded = json_encode($element, JSON_THROW_ON_ERROR);

        return strlen(json_encode($encoded, JSON_THROW_ON_ERROR)) - 1;
    }

    private function fits(int $bytes): bool
    {
        return $this->envelopeBytes + $bytes <= $this->limit;
    }

    /**
     * @param  array<array-key, mixed>  $item
     */
    private function logSkipped(array $item, int $bytes): void
    {
        Log::warning('Skipped oversized realtime update.', [
            'event' => $this->eventName,
            'id' => $item['id'] ?? null,
            'bytes' => $bytes,
            'limit' => $this->limit,
        ]);
    }
}
