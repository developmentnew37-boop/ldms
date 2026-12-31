<?php

namespace Tests\Unit;

use App\Support\ClassifyRemoteBatchLinkOutcome;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ClassifyRemoteBatchLinkOutcomeTest extends TestCase
{
    #[DataProvider('statusOutcomes')]
    public function test_classifies_http_status(int $status, string $expectedType): void
    {
        Http::fake([
            '*' => Http::response(['message' => 'x'], $status),
        ]);

        $outcome = ClassifyRemoteBatchLinkOutcome::fromResponse(
            Http::get('https://example.test/api'),
            'Unconfirmed remote change.',
        );

        $this->assertSame($expectedType, $outcome['type']);
        $this->assertSame($status, $outcome['http_status']);
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function statusOutcomes(): array
    {
        return [
            'unauthorized' => [401, 'permanent'],
            'forbidden' => [403, 'permanent'],
            'not found' => [404, 'permanent'],
            'unprocessable' => [422, 'permanent'],
            'rate limited' => [429, 'host_pressure'],
            'unavailable' => [503, 'host_pressure'],
            'loop detected' => [508, 'soft'],
            'cloudflare timeout' => [522, 'soft'],
            'server error' => [500, 'soft'],
        ];
    }

    public function test_success_payload_includes_deleted_count(): void
    {
        Http::fake([
            '*' => Http::response(['status' => true, 'deleted_count' => 4], 200),
        ]);

        $outcome = ClassifyRemoteBatchLinkOutcome::fromResponse(
            Http::get('https://example.test/api'),
            'Unconfirmed remote change.',
        );

        $this->assertSame('success', $outcome['type']);
        $this->assertSame(4, $outcome['deleted_count']);
    }

    public function test_unconfirmed_200_is_soft(): void
    {
        Http::fake([
            '*' => Http::response(['status' => false], 200),
        ]);

        $outcome = ClassifyRemoteBatchLinkOutcome::fromResponse(
            Http::get('https://example.test/api'),
            'Unconfirmed remote change.',
        );

        $this->assertSame('soft', $outcome['type']);
        $this->assertSame('Unconfirmed remote change.', $outcome['message']);
    }
}
