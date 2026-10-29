<?php

namespace App\Modules\Website\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cloudflare Turnstile anti-bot check of the public request form.
 */
class TurnstileVerifier
{
    public function verify(?string $token, string $ip): bool
    {
        $secret = (string) config('website.turnstile.secret');

        // Without a secret (local dev) the check is skipped, except in
        // production where a missing configuration must not open the form.
        if ($secret === '') {
            if (app()->isProduction()) {
                Log::error('TURNSTILE_SECRET_KEY manquant : demandes du site refusées.');
                return false;
            }
            return true;
        }

        if (blank($token)) {
            return false;
        }

        try {
            $response = Http::asForm()->timeout(5)->post(config('website.turnstile.verify_url'), [
                'secret'   => $secret,
                'response' => $token,
                'remoteip' => $ip,
            ]);

            return (bool) $response->json('success', false);
        } catch (\Throwable $e) {
            Log::warning('Vérification Turnstile impossible : ' . $e->getMessage());
            return false;
        }
    }
}
