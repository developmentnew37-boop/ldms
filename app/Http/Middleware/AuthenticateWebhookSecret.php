<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Models\UserWebhook;
use App\Models\WebhookEvent;
use App\Services\UserWebhookService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateWebhookSecret
{
    public function __construct(private UserWebhookService $webhooks) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();
        $webhook = $this->webhooks->findByPresentedSecret($token);
        $user = $webhook?->user;

        if (! $webhook instanceof UserWebhook || ! $user instanceof User || $user->isDisabled()) {
            WebhookEvent::record(
                $user instanceof User ? (int) $user->id : null,
                'unauthorized',
                401,
                'Unauthorized.',
            );

            return response()->json([
                'message' => 'Unauthorized.',
            ], 401);
        }

        $request->attributes->set('webhook', $webhook);
        $request->attributes->set('webhookUser', $user);

        return $next($request);
    }
}
