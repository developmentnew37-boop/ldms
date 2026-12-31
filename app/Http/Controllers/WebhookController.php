<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreWebhookDomainRequest;
use App\Models\User;
use App\Models\UserWebhook;
use App\Models\WebhookEvent;
use App\Services\WebhookDomainIntake;
use App\Support\WebhookDomainType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class WebhookController extends Controller
{
    public function store(StoreWebhookDomainRequest $request, WebhookDomainIntake $intake): JsonResponse
    {
        $user = $this->webhookUser($request);
        $webhook = $this->webhook($request);
        $validated = $request->validated();

        try {
            $result = $intake->handle($user, [
                'domain' => (string) $validated['domain'],
                'domain_type' => (int) $validated['domain_type'],
                'api_key' => (string) $validated['api_key'],
                'notes' => $validated['notes'] ?? null,
                'category' => $validated['category'] ?? null,
                'group' => $validated['group'] ?? null,
                'notes_provided' => $request->exists('notes'),
            ]);
        } catch (ValidationException $exception) {
            WebhookEvent::record(
                (int) $user->id,
                'rejected',
                422,
                (string) (collect($exception->errors())->flatten()->first() ?: 'The webhook payload is invalid.'),
                is_string($validated['domain'] ?? null) ? trim((string) $validated['domain']) : null,
                isset($validated['domain_type']) ? WebhookDomainType::label((int) $validated['domain_type']) : null,
            );

            throw $exception;
        }

        $status = $result['created'] ? 201 : 200;
        $message = $result['created'] ? 'Domain created.' : 'Domain updated.';

        WebhookEvent::record(
            (int) $user->id,
            $result['created'] ? 'created' : 'updated',
            $status,
            $message,
            $result['hostname'],
            $result['domain_type'],
        );

        return response()->json([
            'message' => $message,
            'domain' => $result['hostname'],
            'domain_type' => $result['domain_type'],
            'connection_status' => $result['connection_status'],
            'webhook_secret' => $webhook->refresh()->secret,
        ], $status);
    }

    public function secret(Request $request): JsonResponse
    {
        $user = $this->webhookUser($request);
        $webhook = $this->webhook($request);

        WebhookEvent::record(
            (int) $user->id,
            'secret',
            200,
            'Webhook secret returned.',
        );

        return response()->json([
            'webhook_secret' => $webhook->refresh()->secret,
        ]);
    }

    private function webhookUser(Request $request): User
    {
        $user = $request->attributes->get('webhookUser');

        if (! $user instanceof User) {
            abort(401);
        }

        return $user;
    }

    private function webhook(Request $request): UserWebhook
    {
        $webhook = $request->attributes->get('webhook');

        if (! $webhook instanceof UserWebhook) {
            abort(401);
        }

        return $webhook;
    }
}
