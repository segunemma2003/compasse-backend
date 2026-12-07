<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A subject teacher per arm: "Mathematics, JSS ONE — GOLD: Mr A, DIAMOND: Mrs B". A teacher given a
 * subject for one arm sees and scores only that arm's pupils; no arm = the whole class (as before).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('teacher_subjects') || Schema::hasColumn('teacher_subjects', 'arm_id')) {
            return;
        }
        Schema::table('teacher_subjects', function (Blueprint $t) {
            $t->unsignedBigInteger('arm_id')->nullable()->after('class_id');
            $t->index(['subject_id', 'arm_id']);
        });
        // The old unique key (teacher, subject, class) would stop one teacher taking two arms.
        try {
            Schema::table('teacher_subjects', function (Blueprint $t) {
                $t->index('teacher_id', 'teacher_subjects_teacher_only_index');   // keeps the foreign key indexed
            });
        } catch (\Throwable) {
        }
        try {
            Schema::table('teacher_subjects', fn (Blueprint $t) => $t->dropUnique(['teacher_id', 'subject_id', 'class_id']));
        } catch (\Throwable) {
        }
        try {
            Schema::table('teacher_subjects', fn (Blueprint $t) => $t->unique(['teacher_id', 'subject_id', 'class_id', 'arm_id'], 'teacher_subjects_teacher_subject_class_arm_unique'));
        } catch (\Throwable) {
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('teacher_subjects', 'arm_id')) {
            Schema::table('teacher_subjects', function (Blueprint $t) {
                $t->dropIndex(['subject_id', 'arm_id']);
                $t->dropColumn('arm_id');
            });
        }
    }
};
