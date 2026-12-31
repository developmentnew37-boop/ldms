<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Support\AppSettings;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && in_array($user->role, ['super_admin', 'admin'], true);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'default_chunksize' => ['required', 'integer', 'min:1', 'max:10000'],
            'max_concurrent_per_group' => ['required', 'integer', 'min:1', 'max:100'],
            'run_budget_seconds' => ['required', 'integer', 'min:1', 'max:600'],
            'job_timeout_seconds' => ['required', 'integer', 'min:1', 'max:600'],
            'http_connect_timeout_seconds' => ['required', 'integer', 'min:1', 'max:120'],
            'http_timeout_seconds' => ['required', 'integer', 'min:1', 'max:600'],
            'max_send_attempts' => ['required', 'integer', 'min:1', 'max:100'],
            'queue_tries' => ['required', 'integer', 'min:1', 'max:10000'],
            'continue_release_seconds' => ['required', 'integer', 'min:1', 'max:600'],
            'group_slot_ttl_seconds' => ['required', 'integer', 'min:1', 'max:7200'],
            'soft_transient_backoff' => ['required', 'string', 'max:255'],
            'host_pressure_backoff' => ['required', 'string', 'max:255'],
            'auto_retry_enabled' => ['required', 'in:0,1'],
            'auto_retry_at' => ['required', 'date_format:H:i'],
            'auto_retry_batch_limit' => ['required', 'integer', 'min:1', 'max:50'],
            'auto_retry_max_pending_jobs' => ['required', 'integer', 'min:0', 'max:10000'],
            'auto_retry_max_pending_deletion_jobs' => ['required', 'integer', 'min:0', 'max:10000'],
            'webhook_rotate_hours' => ['required', 'integer', 'min:1', 'max:8760'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'default_chunksize.min' => 'Default chunk size must be at least 1.',
            'soft_transient_backoff.required' => 'Enter at least one soft transient backoff value.',
            'host_pressure_backoff.required' => 'Enter at least one host pressure backoff value.',
            'run_budget_seconds.max' => 'Run budget cannot exceed 600 seconds.',
            'job_timeout_seconds.max' => 'Job timeout cannot exceed 600 seconds.',
            'webhook_rotate_hours.required' => 'Enter how often webhook secrets must rotate.',
            'webhook_rotate_hours.min' => 'Webhook secrets must rotate at least every 1 hour.',
            'webhook_rotate_hours.max' => 'Webhook rotation cannot exceed 8760 hours.',
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $validator->errors()->hasAny([
                    'run_budget_seconds',
                    'job_timeout_seconds',
                    'group_slot_ttl_seconds',
                    'http_connect_timeout_seconds',
                    'http_timeout_seconds',
                ])) {
                    $runBudget = (int) $this->input('run_budget_seconds');
                    $jobTimeout = (int) $this->input('job_timeout_seconds');
                    $slotTtl = (int) $this->input('group_slot_ttl_seconds');
                    $httpConnect = (int) $this->input('http_connect_timeout_seconds');
                    $httpTimeout = (int) $this->input('http_timeout_seconds');

                    if ($jobTimeout < $runBudget) {
                        $validator->errors()->add(
                            'job_timeout_seconds',
                            'Job timeout must be at least the run budget.',
                        );
                    }

                    if ($slotTtl < ($runBudget + 10)) {
                        $validator->errors()->add(
                            'group_slot_ttl_seconds',
                            'Group slot TTL must be at least run budget + 10 seconds.',
                        );
                    }

                    if ($httpTimeout < $httpConnect) {
                        $validator->errors()->add(
                            'http_timeout_seconds',
                            'HTTP timeout must be at least the connect timeout.',
                        );
                    }
                }

                if (! $validator->errors()->has('soft_transient_backoff')) {
                    $this->validateBackoff($validator, 'soft_transient_backoff');
                }

                if (! $validator->errors()->has('host_pressure_backoff')) {
                    $this->validateBackoff($validator, 'host_pressure_backoff');
                }
            },
        ];
    }

    /**
     * @return array<string, int|string>
     */
    public function settingsPayload(): array
    {
        $validated = $this->validated();

        return [
            'default_chunksize' => (int) $validated['default_chunksize'],
            'max_concurrent_per_group' => (int) $validated['max_concurrent_per_group'],
            'run_budget_seconds' => (int) $validated['run_budget_seconds'],
            'job_timeout_seconds' => (int) $validated['job_timeout_seconds'],
            'http_connect_timeout_seconds' => (int) $validated['http_connect_timeout_seconds'],
            'http_timeout_seconds' => (int) $validated['http_timeout_seconds'],
            'max_send_attempts' => (int) $validated['max_send_attempts'],
            'queue_tries' => (int) $validated['queue_tries'],
            'continue_release_seconds' => (int) $validated['continue_release_seconds'],
            'group_slot_ttl_seconds' => (int) $validated['group_slot_ttl_seconds'],
            'soft_transient_backoff' => AppSettings::formatIntList(
                AppSettings::parseIntList((string) $validated['soft_transient_backoff']),
            ),
            'host_pressure_backoff' => AppSettings::formatIntList(
                AppSettings::parseIntList((string) $validated['host_pressure_backoff']),
            ),
            'auto_retry_enabled' => (int) $validated['auto_retry_enabled'],
            'auto_retry_at' => (string) $validated['auto_retry_at'],
            'auto_retry_batch_limit' => (int) $validated['auto_retry_batch_limit'],
            'auto_retry_max_pending_jobs' => (int) $validated['auto_retry_max_pending_jobs'],
            'auto_retry_max_pending_deletion_jobs' => (int) $validated['auto_retry_max_pending_deletion_jobs'],
            'webhook_rotate_hours' => (int) $validated['webhook_rotate_hours'],
        ];
    }

    private function validateBackoff(Validator $validator, string $field): void
    {
        $raw = trim((string) $this->input($field, ''));
        $parts = preg_split('/\s*,\s*/', $raw) ?: [];
        $ints = [];

        foreach ($parts as $part) {
            if ($part === '') {
                $validator->errors()->add($field, 'Backoff values cannot be empty.');

                return;
            }

            if (! preg_match('/^[1-9]\d*$/', $part)) {
                $validator->errors()->add($field, 'Backoff values must be positive whole numbers separated by commas.');

                return;
            }

            $ints[] = (int) $part;
        }

        if ($ints === []) {
            $validator->errors()->add($field, 'Enter at least one backoff value.');

            return;
        }

        $sorted = $ints;
        sort($sorted);

        if ($sorted !== $ints) {
            $validator->errors()->add($field, 'Backoff values must be in ascending order.');
        }
    }
}
