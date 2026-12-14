<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** SMS units Compasse gives a school (+) and the SMS it sends (−). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sms_units')) {
            return;
        }
        Schema::create('sms_units', function (Blueprint $table) {
            $table->id();
            $table->integer('units');
            $table->string('reason')->nullable();
            $table->string('given_by')->nullable();
            $table->timestamps();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_units');
    }
};
