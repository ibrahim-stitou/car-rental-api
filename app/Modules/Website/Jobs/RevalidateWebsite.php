<?php

namespace App\Modules\Website\Jobs;

use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Asks the public website to refresh its cached pages (Next.js on-demand
 * revalidation by tag) after a catalogue or content change. Dispatched after
 * the response; a website that is down never fails the admin action.
 *
 * Tags: site, vehicles, vehicle:{slug}, agencies, agency:{slug}
 */
class RevalidateWebsite
{
    use Dispatchable;

    public function __construct(public array $tags) {}

    public function handle(): void
    {
        $secret = (string) config('website.revalidate_secret');
        if ($secret === '' || $this->tags === []) {
            return;
        }

        try {
            Http::timeout(5)
                ->withHeaders(['X-Revalidate-Secret' => $secret])
                ->post(rtrim(config('website.url'), '/') . '/api/revalidate', ['tags' => array_values(array_unique($this->tags))]);
        } catch (\Throwable $e) {
            Log::info('Revalidation du site impossible : ' . $e->getMessage());
        }
    }
}
