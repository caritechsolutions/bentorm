<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Timetables, for routes that publish one (Transport Board buses).
 *
 *   psv_routes.timetable   JSON {"1": [seconds after midnight, …], … "7": […]}: departures from the first stop for
 *                          each day of the week (1 = Monday). A time past 86400 is after midnight, on that day's service.
 *   psv_stops.time_s       seconds after leaving the first stop that the vehicle is due at this stop.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('psv_routes', function (Blueprint $t) {
            $t->longText('timetable')->nullable()->after('headway_minutes');
        });
        Schema::table('psv_stops', function (Blueprint $t) {
            $t->unsignedInteger('time_s')->nullable()->after('offset_m');
        });
    }

    public function down(): void
    {
        Schema::table('psv_routes', fn (Blueprint $t) => $t->dropColumn('timetable'));
        Schema::table('psv_stops', fn (Blueprint $t) => $t->dropColumn('time_s'));
    }
};
