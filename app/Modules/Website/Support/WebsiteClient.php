<?php

namespace App\Modules\Website\Support;

use Illuminate\Http\Request;

/**
 * Who is calling the public API: the visitor's real IP and preferred locale.
 */
class WebsiteClient
{
    /**
     * The website calls the API from its own server, so request->ip() is the
     * website server for every visitor. Its forwarded X-Client-Ip is trusted
     * only together with the shared X-Website-Key secret.
     */
    public static function ip(Request $request): string
    {
        $key       = (string) config('website.api_key');
        $forwarded = $request->header('X-Client-Ip');

        if ($key !== ''
            && hash_equals($key, (string) $request->header('X-Website-Key'))
            && filter_var($forwarded, FILTER_VALIDATE_IP)) {
            return $forwarded;
        }

        return (string) $request->ip();
    }

    public static function locale(Request $request): string
    {
        $locales = config('website.locales');
        $asked   = $request->query('locale') ?? $request->input('locale');

        if (in_array($asked, $locales, true)) {
            return $asked;
        }

        $preferred = substr((string) $request->getPreferredLanguage($locales), 0, 2);

        return in_array($preferred, $locales, true) ? $preferred : config('website.default_locale');
    }
}
