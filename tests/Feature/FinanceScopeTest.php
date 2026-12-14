<?php

namespace Tests\Feature;

use App\Support\FinanceFigures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The Finance figures for one term or session (all terms together mixed First and Second term). */
class FinanceScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['payments', 'fees', 'students', 'terms'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::create('terms', fn ($t) => [$t->id(), $t->unsignedBigInteger('academic_year_id'), $t->string('name'), $t->boolean('is_current')->default(false), $t->date('start_date')->nullable(), $t->date('end_date')->nullable(), $t->timestamps()]);
        Schema::create('students', fn ($t) => [$t->id(), $t->string('first_name')->nullable(), $t->timestamps(), $t->softDeletes()]);
        Schema::create('fees', fn ($t) => [$t->id(), $t->unsignedBigInteger('student_id'), $t->unsignedBigInteger('term_id')->nullable(), $t->unsignedBigInteger('academic_year_id')->nullable(),
            $t->decimal('amount', 12, 2), $t->decimal('amount_paid', 12, 2)->default(0), $t->decimal('balance', 12, 2)->default(0), $t->string('status')->default('pending'), $t->timestamps()]);
        Schema::create('payments', fn ($t) => [$t->id(), $t->unsignedBigInteger('fee_id')->nullable(), $t->decimal('amount', 12, 2), $t->string('status')->default('confirmed'), $t->date('payment_date')->nullable(), $t->timestamps()]);

        DB::table('terms')->insert([['id' => 1, 'academic_year_id' => 1, 'name' => 'First Term', 'is_current' => false], ['id' => 2, 'academic_year_id' => 1, 'name' => 'Second Term', 'is_current' => true]]);
        DB::table('students')->insert(['id' => 1, 'first_name' => 'Ada']);
        DB::table('fees')->insert([
            ['id' => 1, 'student_id' => 1, 'term_id' => 1, 'academic_year_id' => 1, 'amount' => 100000, 'amount_paid' => 100000, 'balance' => 0, 'status' => 'paid'],
            ['id' => 2, 'student_id' => 1, 'term_id' => 2, 'academic_year_id' => 1, 'amount' => 120000, 'amount_paid' => 20000, 'balance' => 100000, 'status' => 'partial'],
        ]);
        DB::table('payments')->insert([['fee_id' => 1, 'amount' => 100000, 'payment_date' => now()], ['fee_id' => 2, 'amount' => 20000, 'payment_date' => now()]]);
    }

    public function test_figures_for_a_term_a_session_or_every_term(): void
    {
        $second = FinanceFigures::totals(['term_id' => 2]);
        $this->assertEquals(120000, $second['expected']);
        $this->assertEquals(20000, $second['collected']);
        $this->assertEquals(100000, $second['outstanding']);

        $session = FinanceFigures::totals(['academic_year_id' => 1]);
        $this->assertEquals(220000, $session['expected']);
        $this->assertEquals(120000, $session['collected']);

        $this->assertEquals(220000, FinanceFigures::totals()['expected']);
    }
}
