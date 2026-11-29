<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Duty on a day of the week (e.g. every Monday) for a whole term, besides the weekly roster.
     * Such a row has weekday 1–7 (Monday = 1) and term_id (null = every term), and no week_start.
     */
    public function up(): void
    {
        if (! Schema::hasTable('staff_duties')) {
            return;
        }
        Schema::table('staff_duties', function (Blueprint $t) {
            if (! Schema::hasColumn('staff_duties', 'weekday')) {
                $t->unsignedTinyInteger('weekday')->nullable()->index();
                $t->unsignedBigInteger('term_id')->nullable()->index();
            }
        });
        Schema::table('staff_duties', function (Blueprint $t) {
            $t->date('week_start')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('staff_duties', 'weekday')) {
            Schema::table('staff_duties', fn (Blueprint $t) => $t->dropColumn(['weekday', 'term_id']));
        }
    }
};
