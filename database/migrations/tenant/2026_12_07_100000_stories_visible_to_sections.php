<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A class story can go to some arms only: ["classId:armId", …]; null = the whole class. */
    public function up(): void
    {
        if (Schema::hasTable('stories') && ! Schema::hasColumn('stories', 'visible_to_sections')) {
            Schema::table('stories', fn (Blueprint $t) => $t->json('visible_to_sections')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('stories', 'visible_to_sections')) {
            Schema::table('stories', fn (Blueprint $t) => $t->dropColumn('visible_to_sections'));
        }
    }
};
