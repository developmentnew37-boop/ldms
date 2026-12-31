<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\UserWebhookService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WebhookPageController extends Controller
{
    public function show(Request $request, UserWebhookService $webhooks): View
    {
        $user = $this->user($request);
        $webhook = $webhooks->ensureFor($user);
        $hours = max(1, (int) config('ldms.webhook_rotate_hours', 24));
        $rotatedAt = $webhook->rotated_at;
        $nextRotation = $rotatedAt?->clone()->addHours($hours);

        return view('admin.webhook', [
            'webhookUrl' => url('/webhooks/domains'),
            'secretUrl' => url('/webhooks/secret'),
            'secret' => $webhook->secret,
            'rotatedAt' => $rotatedAt,
            'nextRotation' => $nextRotation,
            'rotateHours' => $hours,
            'previousValidUntil' => $webhook->previous_valid_until,
            'events' => WebhookEvent::query()
                ->where('user_id', $user->id)
                ->orderByDesc('id')
                ->limit(50)
                ->get(),
        ]);
    }

    public function rotate(Request $request, UserWebhookService $webhooks): RedirectResponse
    {
        $user = $this->user($request);
        $webhooks->rotate($webhooks->ensureFor($user));

        return redirect()
            ->route('admin.webhook.show')
            ->with('toast', [
                'type' => 'success',
                'message' => 'Webhook secret rotated. The previous secret stays valid for 1 hour.',
            ]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            abort(401);
        }

        return $user;
    }
}
