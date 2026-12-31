<?php

namespace Tests\Feature;

use App\Models\Domain;
use Tests\TestCase;

class DomainAttemptStateTest extends TestCase
{
    public function test_a_finished_401_is_one_of_one_and_can_be_retried(): void
    {
        $domain = $this->domain([
            'last_error' => 401,
            'last_health_error' => 'Invalid API key.',
            'last_checked_at' => now()->subMinute(),
            'check_attempts' => 1,
            'updated_at' => now()->subMinute(),
        ]);

        $this->assertSame('invalid', $domain->connectionState()['connection']);
        $this->assertSame('401', $domain->lastErrorLabel());
        $this->assertSame(1, $domain->attemptTotal());
        $this->assertTrue($domain->canRetry());
    }

    public function test_a_finished_timeout_is_not_connected_and_has_no_numeric_code(): void
    {
        $domain = $this->domain([
            'last_error' => null,
            'last_health_error' => 'The connection timed out.',
            'last_checked_at' => now()->subMinute(),
            'check_attempts' => 5,
            'updated_at' => now()->subMinute(),
        ]);

        $this->assertSame('unreachable', $domain->connectionState()['connection']);
        $this->assertSame('Timeout', $domain->lastErrorLabel());
        $this->assertSame(5, $domain->attemptTotal());
        $this->assertTrue($domain->canRetry());
    }

    public function test_an_open_check_reports_five_possible_attempts(): void
    {
        $domain = $this->domain([
            'check_attempts' => 2,
            'next_attempt_at' => now()->addMinutes(5),
        ]);

        $this->assertSame('checking', $domain->connectionState()['connection']);
        $this->assertSame(5, $domain->attemptTotal());
    }

    public function test_a_connected_domain_without_attempt_history_cannot_be_retried(): void
    {
        $domain = $this->domain([
            'last_error' => null,
            'last_health_error' => null,
            'last_checked_at' => now()->subDay(),
            'check_attempts' => 0,
        ]);

        $this->assertSame('connected', $domain->connectionState()['connection']);
        $this->assertNull($domain->lastErrorLabel());
        $this->assertFalse($domain->canRetry());
    }

    public function test_retry_stays_hidden_while_a_check_is_due_or_in_flight(): void
    {
        $countingDown = $this->domain([
            'last_error' => 503,
            'last_health_error' => 'The domain could not be reached.',
            'check_attempts' => 1,
            'next_attempt_at' => now()->addSeconds(5),
            'updated_at' => now(),
        ]);
        $waitingForWorker = $this->domain([
            'last_error' => 503,
            'last_health_error' => 'The domain could not be reached.',
            'check_attempts' => 1,
            'next_attempt_at' => now()->subSeconds(10),
            'updated_at' => now()->subSeconds(10),
        ]);
        $requestInFlight = $this->domain([
            'last_error' => 503,
            'last_health_error' => 'The domain could not be reached.',
            'check_attempts' => 2,
            'check_started_at' => now(),
            'updated_at' => now(),
        ]);
        $justQueued = $this->domain([
            'check_attempts' => 0,
            'updated_at' => now(),
        ]);

        $this->assertFalse($countingDown->canRetry());
        $this->assertFalse($waitingForWorker->canRetry());
        $this->assertFalse($requestInFlight->canRetry());
        $this->assertFalse($justQueued->canRetry());
    }

    public function test_retry_appears_when_the_worker_missed_the_countdown(): void
    {
        $domain = $this->domain([
            'last_error' => 503,
            'last_health_error' => 'The domain could not be reached.',
            'check_attempts' => 1,
            'next_attempt_at' => now()->subSeconds(40),
            'updated_at' => now()->subSeconds(40),
        ]);

        $this->assertTrue($domain->canRetry());
        $this->assertSame('503', $domain->lastErrorLabel());
        $this->assertSame('checking', $domain->connectionState()['connection']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function domain(array $attributes): Domain
    {
        $domain = new Domain;
        $domain->forceFill($attributes);

        return $domain;
    }
}
