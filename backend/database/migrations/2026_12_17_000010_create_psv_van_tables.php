<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Van tracking (ZRs and minibuses).
 *
 *   psv_vans               a fleet's van, fixed by its owner to one route number; checked by an admin before it shows
 *   fleet_driver_psv_van   which of the fleet's drivers may drive which van (one driver in a van at a time)
 *   psv_duties             a driver on the road in a van: when, and where the van is now
 *   psv_van_ratings        a rider's rating of a van (one per rider per van per day)
 *   psv_alerts             speeding and off-route, for the owner and admins
 *
 * All new tables — nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('psv_vans', function (Blueprint $t) {
            $t->id();
            $t->ulid('public_id')->unique();
            $t->foreignId('fleet_id')->constrained()->cascadeOnDelete();
            $t->string('operator', 24);                 // zr | minibus
            $t->string('number', 16);                   // the route number it runs, e.g. "11"
            $t->string('plate', 16)->unique();
            $t->string('label', 60)->nullable();        // name painted on the van, if any
            $t->string('colour', 32)->nullable();
            $t->unsignedSmallInteger('seats')->nullable();
            $t->string('status', 16)->default('pending')->index(); // pending | approved | rejected | suspended
            $t->string('status_note', 255)->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->decimal('rating_avg', 3, 2)->nullable();
            $t->unsignedInteger('rating_count')->default(0);
            $t->timestamps();
            $t->index(['operator', 'number']);
        });

        Schema::create('fleet_driver_psv_van', function (Blueprint $t) {
            $t->foreignId('fleet_driver_id')->constrained('fleet_drivers')->cascadeOnDelete();
            $t->foreignId('psv_van_id')->constrained('psv_vans')->cascadeOnDelete();
            $t->primary(['fleet_driver_id', 'psv_van_id']);
        });

        Schema::create('psv_duties', function (Blueprint $t) {
            $t->id();
            $t->ulid('public_id')->unique();
            $t->foreignId('psv_van_id')->constrained('psv_vans')->cascadeOnDelete();
            $t->foreignId('fleet_id')->constrained()->cascadeOnDelete();
            $t->foreignId('driver_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('psv_route_id')->nullable()->constrained('psv_routes')->nullOnDelete(); // direction it is travelling now
            $t->timestamp('started_at');
            $t->timestamp('ended_at')->nullable()->index();
            $t->string('ended_reason', 24)->nullable(); // driver | quiet | owner | admin
            $t->decimal('lat', 10, 7)->nullable();
            $t->decimal('lng', 10, 7)->nullable();
            $t->decimal('speed_kmh', 5, 1)->nullable();
            $t->unsignedSmallInteger('heading')->nullable();
            $t->unsignedInteger('offset_m')->nullable();   // how far along the route
            $t->unsignedInteger('off_line_m')->nullable();  // how far from the route line
            $t->timestamp('located_at')->nullable()->index();
            $t->timestamp('off_route_since')->nullable();
            $t->decimal('max_speed_kmh', 5, 1)->default(0);
            $t->unsignedInteger('distance_m')->default(0);
            $t->timestamps();
            $t->index(['psv_van_id', 'ended_at']);
            $t->index(['driver_id', 'ended_at']);
        });

        Schema::create('psv_van_ratings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('psv_van_id')->constrained('psv_vans')->cascadeOnDelete();
            $t->foreignId('psv_duty_id')->nullable()->constrained('psv_duties')->nullOnDelete();
            $t->foreignId('driver_id')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('rater_id')->constrained('users')->cascadeOnDelete();
            $t->unsignedTinyInteger('score');
            $t->string('comment', 500)->nullable();
            $t->date('rated_on');
            $t->timestamps();
            $t->unique(['psv_van_id', 'rater_id', 'rated_on']);
        });

        Schema::create('psv_alerts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('psv_van_id')->constrained('psv_vans')->cascadeOnDelete();
            $t->foreignId('psv_duty_id')->constrained('psv_duties')->cascadeOnDelete();
            $t->foreignId('fleet_id')->constrained()->cascadeOnDelete();
            $t->foreignId('driver_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('type', 16)->index();            // speeding | off_route
            $t->decimal('peak', 8, 1);                  // highest speed (km/h) or furthest from the route (m)
            $t->decimal('threshold', 8, 1);             // the limit in force at the time
            $t->decimal('lat', 10, 7)->nullable();
            $t->decimal('lng', 10, 7)->nullable();
            $t->timestamp('started_at');
            $t->timestamp('ended_at')->nullable();
            $t->timestamps();
            $t->index(['fleet_id', 'started_at']);
            $t->index(['psv_duty_id', 'type', 'ended_at']);
        });
    }

    public function down(): void
    {
        foreach (['psv_alerts', 'psv_van_ratings', 'psv_duties', 'fleet_driver_psv_van', 'psv_vans'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
