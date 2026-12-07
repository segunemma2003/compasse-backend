<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The school can reset a student's CBT (start again) or reopen it with extra time when something
     * went wrong (power, network, wrong submit) — even after the exam's window has closed.
     */
    public function up(): void
    {
        if (Schema::hasTable('exam_attempts') && ! Schema::hasColumn('exam_attempts', 'reopened_until')) {
            Schema::table('exam_attempts', function (Blueprint $t) {
                $t->timestamp('reopened_until')->nullable();   // the student may (re)sit it until then, whatever the exam window
                $t->text('reset_note')->nullable();             // who reset / reopened it, when and why
            });
        }
        // A reset attempt has no start time until the student opens the exam again.
        if (Schema::hasColumn('exam_attempts', 'started_at')) {
            Schema::table('exam_attempts', fn (Blueprint $t) => $t->dateTime('started_at')->nullable()->change());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('exam_attempts', 'reopened_until')) {
            Schema::table('exam_attempts', fn (Blueprint $t) => $t->dropColumn(['reopened_until', 'reset_note']));
        }
    }
};
