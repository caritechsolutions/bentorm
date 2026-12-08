<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * For imported routes: where the route came from ("ta:zr:10:out"), so running an import again updates nothing twice,
 * and what the import found when drafting the line (places it could not find). Neither is shown to riders.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('psv_routes', function (Blueprint $t) {
            $t->string('source_ref', 64)->nullable()->unique()->after('source_description');
            $t->text('source_notes')->nullable()->after('source_ref');
        });
    }

    public function down(): void
    {
        Schema::table('psv_routes', function (Blueprint $t) {
            $t->dropUnique(['source_ref']);
            $t->dropColumn(['source_ref', 'source_notes']);
        });
    }
};
