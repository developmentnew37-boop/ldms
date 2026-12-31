<?php

namespace App\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AuthResponse
{
    public static function message(string $message, int $status = 200): JsonResponse
    {
        return response()->json(['message' => $message], $status);
    }

    public static function to(string $message, string $url, int $status = 200): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'redirect' => $url,
        ], $status);
    }

    public static function away(Request $request, string $message, string $url, int $status = 200): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return self::to($message, $url, $status);
        }

        return redirect()->to($url);
    }
}
