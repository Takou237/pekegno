<?php

use App\Jobs\PenalizeInactiveCommercials;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(new PenalizeInactiveCommercials)->dailyAt('01:00');
// B20 : statuts des sessions (dates) et inscriptions terminées en fin de formation.
Schedule::command('academy:refresh-statuses')->dailyAt('00:15');
Schedule::command('subscriptions:check-expiry')->dailyAt('06:00');
Schedule::command('agency:check-renewals')->dailyAt('06:15');
// B20 : statuts de contrats recalculés même sans passage sur les écrans.
Schedule::command('contracts:refresh-status')->dailyAt('06:30');
// Lot 7 : créances échues (factures validées non soldées après échéance).
Schedule::command('invoices:check-overdue')->dailyAt('06:45');
// Primes mensuelles des règles par rôle (mois écoulé), le 1er de chaque mois.
Schedule::command('commissions:compute-period')->monthlyOn(1, '05:00');
// P19 (01/12) : remplace le bouton « Recalculer les commissions » de la fiche formateur.
Schedule::command('commissions:recalculate')->dailyAt('02:00')->withoutOverlapping();
Schedule::command('treasury:auto-close')->everyMinute()->withoutOverlapping();
Schedule::command('treasury:auto-reopen')->everyMinute()->withoutOverlapping();
