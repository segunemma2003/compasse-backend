<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A class reminder can go to the parents of one arm of the class. */
    public function up(): void
    {
        if (Schema::hasTable('event_reminders') && ! Schema::hasColumn('event_reminders', 'arm_id')) {
            Schema::table('event_reminders', fn (Blueprint $t) => $t->unsignedBigInteger('arm_id')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('event_reminders', 'arm_id')) {
            Schema::table('event_reminders', fn (Blueprint $t) => $t->dropColumn('arm_id'));
        }
    }
};
