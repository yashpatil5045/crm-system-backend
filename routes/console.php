<?php

use App\Http\Controllers\GoogleAdsController;
use App\Models\InboundEvent;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::call(function () {
    GoogleAdsController::syncAllActive();
})->everyTenMinutes()->name('google-ads-sync')->withoutOverlapping();

Schedule::call(function () {
    $days = (int) config('leadhub.retention_days', 90);
    if ($days > 0) {
        InboundEvent::where('created_at', '<', now()->subDays($days))->delete();
    }
})->daily()->name('inbound-events-retention');
