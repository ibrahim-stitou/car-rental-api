<?php

namespace App\Modules\Website\Commands;

use App\Modules\Website\Services\WebReservationService;
use Illuminate\Console\Command;

class ExpireWebReservations extends Command
{
    protected $signature = 'website:expire-requests';

    protected $description = 'Passe en "expirée" les demandes du site non traitées dont la date de départ est passée';

    public function handle(WebReservationService $service): int
    {
        $count = $service->expireStale();
        $this->info("{$count} demande(s) expirée(s).");

        return self::SUCCESS;
    }
}
