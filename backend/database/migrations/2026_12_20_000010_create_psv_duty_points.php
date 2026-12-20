<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Van trails: where a van went while on duty, so an alert can be reviewed on a map afterwards.
 *
 *   psv_duty_points   the breadcrumb trail (about one point every 10 seconds; every point while an alert is open)
 *   psv_duties        + where the trail last recorded a point
 *   psv_alerts        + the alert's own stretch of trail, kept after the day's trail is deleted
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('psv_duty_points', function (Blueprint $t) {
            $t->id();
            $t->foreignId('psv_duty_id')->constrained('psv_duties')->cascadeOnDelete();
            $t->decimal('lat', 10, 7);
            $t->decimal('lng', 10, 7);
            $t->decimal('speed_kmh', 5, 1)->nullable();
            $t->timestamp('recorded_at')->index();
            $t->index(['psv_duty_id', 'recorded_at']);
        });

        Schema::table('psv_duties', function (Blueprint $t) {
            $t->timestamp('trail_at')->nullable();
        });

        Schema::table('psv_alerts', function (Blueprint $t) {
            $t->json('track')->nullable(); // [[lat, lng, unix time, km/h], …] once the day's trail has been deleted
        });
    }

    public function down(): void
    {
        Schema::table('psv_alerts', fn (Blueprint $t) => $t->dropColumn('track'));
        Schema::table('psv_duties', fn (Blueprint $t) => $t->dropColumn('trail_at'));
        Schema::dropIfExists('psv_duty_points');
    }
};
