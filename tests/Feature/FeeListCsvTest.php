<?php

namespace Tests\Feature;

use App\Http\Controllers\FeeController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Finance → Fee Records → Download: every invoice (all pages) with the filters on screen. */
class FeeListCsvTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'classes' => fn ($t) => [$t->id(), $t->string('name'), $t->timestamps()],
            'arms' => fn ($t) => [$t->id(), $t->string('name'), $t->timestamps()],
            'academic_years' => fn ($t) => [$t->id(), $t->string('name'), $t->timestamps()],
            'terms' => fn ($t) => [$t->id(), $t->unsignedBigInteger('academic_year_id'), $t->string('name'), $t->timestamps()],
            'students' => fn ($t) => [$t->id(), $t->unsignedBigInteger('class_id')->nullable(), $t->unsignedBigInteger('arm_id')->nullable(), $t->string('first_name'), $t->string('middle_name')->nullable(), $t->string('last_name'), $t->string('admission_number')->nullable(), $t->timestamps(), $t->softDeletes()],
            'fees' => fn ($t) => [$t->id(), $t->unsignedBigInteger('student_id'), $t->unsignedBigInteger('class_id')->nullable(), $t->unsignedBigInteger('term_id')->nullable(), $t->unsignedBigInteger('academic_year_id')->nullable(), $t->string('fee_type')->nullable(), $t->string('description')->nullable(),
                $t->decimal('amount', 12, 2), $t->decimal('amount_paid', 12, 2)->default(0), $t->decimal('balance', 12, 2)->default(0), $t->date('due_date')->nullable(), $t->string('status')->default('pending'), $t->timestamps()],
            'fee_items' => fn ($t) => [$t->id(), $t->unsignedBigInteger('fee_id'), $t->string('name'), $t->decimal('amount', 12, 2), $t->timestamps()],
        ] as $n => $d) {
            Schema::dropIfExists($n);
            Schema::create($n, $d);
        }
        DB::table('classes')->insert(['id' => 1, 'name' => 'JSS 1']);
        DB::table('arms')->insert(['id' => 1, 'name' => 'A']);
        DB::table('academic_years')->insert(['id' => 1, 'name' => '2026/2027']);
        DB::table('terms')->insert([['id' => 1, 'academic_year_id' => 1, 'name' => 'First Term'], ['id' => 2, 'academic_year_id' => 1, 'name' => 'Second Term']]);
        DB::table('students')->insert(['id' => 1, 'class_id' => 1, 'arm_id' => 1, 'first_name' => 'Ada', 'last_name' => 'Okafor', 'admission_number' => 'R/001']);
        // More than one page's worth, to show the download is not just the page on screen.
        for ($i = 1; $i <= 20; $i++) {
            DB::table('fees')->insert(['id' => $i, 'student_id' => 1, 'class_id' => 1, 'term_id' => 1, 'academic_year_id' => 1, 'description' => "Fee {$i}", 'amount' => 1000, 'amount_paid' => 400, 'balance' => 600, 'status' => 'partial']);
        }
        DB::table('fees')->insert(['id' => 21, 'student_id' => 1, 'class_id' => 1, 'term_id' => 2, 'academic_year_id' => 1, 'description' => 'Second term fees', 'amount' => 5000, 'balance' => 5000]);
        DB::table('fee_items')->insert([['fee_id' => 1, 'name' => 'Tuition', 'amount' => 800], ['fee_id' => 1, 'name' => 'PTA', 'amount' => 200]]);
    }

    public function test_download_has_every_invoice_for_the_chosen_term(): void
    {
        $res = app(FeeController::class)->index(Request::create('/', 'GET', ['format' => 'csv', 'term_id' => 1]));
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
        $rows = array_map('str_getcsv', array_filter(explode("\n", ltrim($res->getContent(), "\xEF\xBB\xBF"))));

        $this->assertSame(['Student', 'Admission No.', 'Class', 'Session', 'Term', 'Fee', 'Items', 'Amount', 'Paid', 'Balance', 'Status', 'Due date'], $rows[0]);
        $lines = array_values(array_filter($rows, fn ($r) => ($r[0] ?? '') === 'Ada Okafor'));
        $this->assertCount(20, $lines, 'every invoice of the term, not one page');
        $fee1 = collect($lines)->firstWhere(5, 'Fee 1');
        $this->assertSame(['R/001', 'JSS 1 A', '2026/2027', 'First Term'], array_slice($fee1, 1, 4));
        $this->assertSame('Tuition: 800.00; PTA: 200.00', $fee1[6]);
        $total = end($rows);
        $this->assertSame('TOTAL (20 invoices)', $total[0]);
        $this->assertEquals([20000, 8000, 12000], array_slice($total, 7, 3));
        $this->assertStringNotContainsString('Second term fees', $res->getContent());
    }
}
