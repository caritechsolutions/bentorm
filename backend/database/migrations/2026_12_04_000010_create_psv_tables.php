<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PSV (public service vehicles: Transport Board buses, minibuses, ZRs).
 *
 *   psv_routes      a route in one direction: the line it follows, its fare and hours. Riders only see published ones.
 *   psv_stops       named boarding points along a route (ZRs and minibuses may also be flagged down anywhere on the line).
 *   psv_recordings  a drive recorded with the driver app's route learner; an admin turns it into a route.
 *   psv_mappers     who may use the route learner.
 *
 * All new tables — nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('psv_recordings', function (Blueprint $t) {
            $t->id();
            $t->ulid('public_id')->unique();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('operator', 24)->nullable();   // transport_board | minibus | zr
            $t->string('number', 16)->nullable();
            $t->string('name', 160)->nullable();
            $t->string('direction', 80)->nullable();
            $t->string('status', 16)->default('recording')->index(); // recording | finished | discarded
            $t->longText('points')->nullable();        // JSON [[lat, lng, unix time, accuracy m], …]
            $t->text('stops')->nullable();             // JSON [{lat, lng, name, t}, …]
            $t->unsignedInteger('point_count')->default(0);
            $t->unsignedInteger('distance_m')->default(0);
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
        });

        Schema::create('psv_routes', function (Blueprint $t) {
            $t->id();
            $t->ulid('public_id')->unique();
            $t->foreignId('service_area_id')->nullable()->constrained()->nullOnDelete();
            $t->string('operator', 24)->index();       // transport_board | minibus | zr
            $t->string('number', 16);
            $t->string('name', 160);                   // e.g. "Bridgetown – Oistins"
            $t->string('direction', 80)->nullable();   // e.g. "To Oistins"
            $t->decimal('fare', 8, 2)->default(0);
            $t->char('currency', 3)->default('BBD');
            $t->string('color', 9)->nullable();
            $t->boolean('hail_anywhere')->default(true); // can be flagged down anywhere along the line
            $t->longText('path')->nullable();          // JSON [[lat, lng], …] in travel order
            $t->unsignedInteger('length_m')->default(0);
            $t->decimal('min_lat', 10, 7)->nullable();
            $t->decimal('max_lat', 10, 7)->nullable();
            $t->decimal('min_lng', 10, 7)->nullable();
            $t->decimal('max_lng', 10, 7)->nullable();
            $t->time('first_departure')->nullable();
            $t->time('last_departure')->nullable();
            $t->unsignedSmallInteger('headway_minutes')->nullable(); // about one every N minutes
            $t->decimal('speed_kmh', 5, 1)->nullable(); // average, from the recording when learned
            $t->string('status', 16)->default('draft')->index(); // draft | published
            $t->foreignId('psv_recording_id')->nullable()->constrained('psv_recordings')->nullOnDelete();
            $t->text('notes')->nullable();
            $t->timestamps();
        });

        Schema::create('psv_stops', function (Blueprint $t) {
            $t->id();
            $t->foreignId('psv_route_id')->constrained('psv_routes')->cascadeOnDelete();
            $t->unsignedSmallInteger('seq')->default(0);
            $t->string('name', 120);
            $t->decimal('lat', 10, 7);
            $t->decimal('lng', 10, 7);
            $t->unsignedInteger('offset_m')->default(0); // distance along the route
            $t->timestamps();
            $t->index(['psv_route_id', 'seq']);
        });

        Schema::create('psv_mappers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $t->string('note', 160)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('psv_mappers');
        Schema::dropIfExists('psv_stops');
        Schema::dropIfExists('psv_routes');
        Schema::dropIfExists('psv_recordings');
    }
};
