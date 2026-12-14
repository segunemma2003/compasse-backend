<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Student portfolio: personal moments (photos, videos, notes) posted for one or a few pupils,
 * seen by those pupils, their parents and staff — like class stories, but for the child.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('stories')) {
            return;
        }
        if (! Schema::hasColumn('stories', 'visible_to_students')) {
            Schema::table('stories', fn (Blueprint $t) => $t->json('visible_to_students')->nullable());
        }
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE stories MODIFY visibility ENUM('public','students','staff','parents','guardians','teachers','admin_only','class_specific','student_specific') NOT NULL DEFAULT 'public'");
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('stories', 'visible_to_students')) {
            Schema::table('stories', fn (Blueprint $t) => $t->dropColumn('visible_to_students'));
        }
    }
};
