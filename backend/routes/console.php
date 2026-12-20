<?php

use App\Models\OtpCode;
use Illuminate\Support\Facades\Schedule;

// Housekeeping
Schedule::call(fn () => OtpCode::query()->where('expires_at', '<', now()->subDay())->delete())->daily()->name('otp:prune');
Schedule::command('sanctum:prune-expired --hours=720')->daily();
Schedule::command('trips:expire-stale')->everyMinute();
Schedule::command('documents:expire')->hourly();
// Document expiry reminders (30 and 7 days ahead, and when expired) — once a day, in the morning in Barbados.
Schedule::call(fn () => app(App\Services\DocumentReminderService::class)->run())->timezone('America/Barbados')->dailyAt('09:00')->name('documents:remind')->withoutOverlapping();
// Shop: orders a store never answered are released after OrderService::ACCEPT_MINUTES.
Schedule::call(fn () => app(App\Services\OrderService::class)->expireUnanswered())->everyMinute()->name('orders:expire')->withoutOverlapping();
// Shop deliveries: send drivers when orders are nearly ready, retry jobs nobody took, alert after a while.
Schedule::call(fn () => app(App\Services\OrderService::class)->dispatchDue())->everyMinute()->name('orders:dispatch')->withoutOverlapping();
// Rides booked for later: hold the card and start finding a driver shortly before pickup.
Schedule::call(fn () => app(App\Services\TripService::class)->startDueScheduled())->everyMinute()->name('trips:scheduled')->withoutOverlapping();
// Safety: calls nobody answered become "missed"; chat is kept 30 days.
Schedule::call(fn () => app(App\Services\CallService::class)->expireRinging())->everyMinute()->name('calls:expire')->withoutOverlapping();
Schedule::call(fn () => App\Models\TripMessage::query()->where('created_at', '<', now()->subDays(30))->delete())->daily()->name('chat:prune');
// Automatic surge: requests vs free drivers per area (App features → Automatic surge).
Schedule::call(fn () => app(App\Services\AutoSurgeService::class)->compute())->everyMinute()->name('surge:auto')->withoutOverlapping();
// Drivers marked online whose phone went quiet for 10 minutes are set offline (and told by push).
Schedule::call(fn () => app(App\Services\TripService::class)->expireSilentDrivers())->everyMinute()->name('drivers:expire-silent')->withoutOverlapping();
// Van tracking: a van whose phone went quiet is taken off duty.
Schedule::call(fn () => app(App\Services\Psv\PsvVanService::class)->endQuiet())->everyMinute()->name('psv:vans-quiet')->withoutOverlapping();
// Van trails older than the days set in App features are deleted; each alert keeps its own stretch.
Schedule::call(fn () => app(App\Services\Psv\PsvVanService::class)->pruneTrails())->dailyAt('03:20')->name('psv:trails-prune')->withoutOverlapping();
