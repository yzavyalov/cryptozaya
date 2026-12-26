<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Phase-one merchant orchestration. Disabled by default.
\Illuminate\Support\Facades\Schedule::command('merchant:processing --apply')
    ->everyTenSeconds()
    ->when(fn () => (bool) config('merchant_processing.enabled'))
    ->withoutOverlapping(2);
