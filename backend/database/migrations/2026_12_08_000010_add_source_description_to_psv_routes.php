<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The route as written by the operator or regulator ("A to B via …"). For admins; used to draft the line. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('psv_routes', function (Blueprint $t) {
            $t->text('source_description')->nullable()->after('notes');
        });
    }

    public function down(): void
    {
        Schema::table('psv_routes', function (Blueprint $t) {
            $t->dropColumn('source_description');
        });
    }
};
