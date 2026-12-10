<?php

use Illuminate\Foundation\Inspiring;
use App\Models\IdempotencyKey;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('idempotency:prune', function (): void {
    $deleted = (new IdempotencyKey)->pruneAll();
    $this->info("Claves expiradas eliminadas: {$deleted}");
})->purpose('Elimina claves de idempotencia que ya expiraron.');

Schedule::command('idempotency:prune')->daily();
Schedule::command('queue:prune-failed --hours=168')->daily();
