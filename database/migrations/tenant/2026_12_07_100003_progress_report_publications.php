<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Preschool Progress Report is published per class and term, like results: parents and pupils
 * see it only once the school publishes it (it could not be published, and parents never saw it
 * unless the class's numeric result had been published).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('progress_report_publications')) {
            Schema::create('progress_report_publications', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('class_id');
                $t->unsignedBigInteger('academic_year_id');
                $t->unsignedBigInteger('term_id')->default(0);   // 0 = the whole year
                $t->unsignedBigInteger('published_by')->nullable();
                $t->timestamp('published_at')->nullable();
                $t->timestamps();
                $t->unique(['class_id', 'academic_year_id', 'term_id'], 'prp_class_year_term');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('progress_report_publications');
    }
};
