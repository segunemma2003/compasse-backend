<?php

namespace Tests\Feature;

use App\Support\CbtScore;
use App\Support\ExamScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** CBT marks are out of the exam's total; drafts the class already sat still count on results. */
class CbtScoreScaleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['answers', 'exam_attempts', 'exam_submissions', 'questions', 'exams'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::create('exams', fn ($t) => [$t->id(), $t->unsignedBigInteger('subject_id')->nullable(), $t->string('status')->default('active'),
            $t->boolean('is_cbt')->default(true), $t->decimal('total_marks', 8, 2), $t->timestamps()]);
        Schema::create('questions', fn ($t) => [$t->id(), $t->unsignedBigInteger('exam_id'), $t->decimal('marks', 8, 2), $t->string('status')->nullable(), $t->timestamps()]);
        Schema::create('exam_attempts', fn ($t) => [$t->id(), $t->unsignedBigInteger('exam_id'), $t->unsignedBigInteger('student_id'), $t->string('status'),
            $t->decimal('total_score', 8, 2)->nullable(), $t->decimal('percentage', 8, 2)->nullable(), $t->timestamps()]);
        Schema::create('answers', fn ($t) => [$t->id(), $t->unsignedBigInteger('exam_attempt_id'), $t->unsignedBigInteger('question_id')->nullable(), $t->decimal('marks_obtained', 8, 2)->nullable(), $t->timestamps()]);
        Schema::create('exam_submissions', fn ($t) => [$t->id(), $t->unsignedBigInteger('exam_id'), $t->unsignedBigInteger('student_id'), $t->decimal('score', 8, 2)->default(0),
            $t->text('remarks')->nullable(), $t->unsignedBigInteger('recorded_by')->nullable(), $t->timestamps()]);
    }

    public function test_marks_above_the_papers_total_are_scaled_down_to_it(): void
    {
        // 21 marks of questions on a paper out of 20: full marks is 20 (100%), not 21 (105%).
        $this->assertSame(['score' => 20.0, 'percentage' => 100.0], CbtScore::scale(21, 20, 21));
        // 40 marks of questions on a paper out of 20: 30 of 40 is 15 of 20.
        $this->assertSame(['score' => 15.0, 'percentage' => 75.0], CbtScore::scale(30, 20, 40));
        // Questions adding up to the total: as marked.
        $this->assertSame(['score' => 16.0, 'percentage' => 80.0], CbtScore::scale(16, 20, 20));
        // Questions worth less than the paper are left as marked (nothing is inflated).
        $this->assertSame(['score' => 19.0, 'percentage' => 47.5], CbtScore::scale(19, 40, 20));
    }

    public function test_existing_scores_are_rescaled_but_a_teachers_own_mark_is_kept(): void
    {
        $exam = DB::table('exams')->insertGetId(['subject_id' => 1, 'total_marks' => 20]);
        foreach (range(1, 4) as $i) {
            DB::table('questions')->insert(['exam_id' => $exam, 'marks' => 10, 'status' => 'active']);   // 40 marks in all
        }
        foreach ([1 => 30, 2 => 40] as $student => $raw) {
            $a = DB::table('exam_attempts')->insertGetId(['exam_id' => $exam, 'student_id' => $student, 'status' => 'completed',
                'total_score' => $raw, 'percentage' => $raw / 20 * 100]);
            DB::table('answers')->insert(['exam_attempt_id' => $a, 'marks_obtained' => $raw]);
        }
        DB::table('exam_submissions')->insert(['exam_id' => $exam, 'student_id' => 1, 'score' => 30]);
        DB::table('exam_submissions')->insert(['exam_id' => $exam, 'student_id' => 2, 'score' => 18]);   // changed by the teacher

        (require base_path('database/migrations/tenant/2026_12_14_100001_rescale_cbt_scores.php'))->up();

        $this->assertEquals(15, DB::table('exam_attempts')->where('student_id', 1)->value('total_score'));
        $this->assertEquals(75, DB::table('exam_attempts')->where('student_id', 1)->value('percentage'));
        $this->assertEquals(20, DB::table('exam_attempts')->where('student_id', 2)->value('total_score'));
        $this->assertEquals(15, DB::table('exam_submissions')->where('student_id', 1)->value('score'));
        $this->assertEquals(18, DB::table('exam_submissions')->where('student_id', 2)->value('score'));
    }

    public function test_a_draft_exam_the_class_already_sat_still_counts(): void
    {
        $sat = DB::table('exams')->insertGetId(['status' => 'draft', 'total_marks' => 20]);
        $unsat = DB::table('exams')->insertGetId(['status' => 'draft', 'total_marks' => 20]);
        $cancelled = DB::table('exams')->insertGetId(['status' => 'cancelled', 'total_marks' => 20]);
        $active = DB::table('exams')->insertGetId(['status' => 'active', 'total_marks' => 20]);
        DB::table('exam_submissions')->insert(['exam_id' => $sat, 'student_id' => 1, 'score' => 12]);
        DB::table('exam_submissions')->insert(['exam_id' => $cancelled, 'student_id' => 1, 'score' => 12]);

        $ids = ExamScope::counted(DB::table('exams'))->pluck('id')->all();
        sort($ids);
        $this->assertSame([$sat, $active], $ids);
        $this->assertNotContains($unsat, $ids);
    }

    public function test_a_question_set_to_2_marks_by_mistake_goes_back_to_1_and_the_scores_are_whole(): void
    {
        // 20 questions on a paper out of 20: 19 of 1 mark and one of 2 by mistake.
        $exam = DB::table('exams')->insertGetId(['subject_id' => 1, 'total_marks' => 20]);
        $qs = [];
        foreach (range(1, 20) as $i) {
            $qs[] = DB::table('questions')->insertGetId(['exam_id' => $exam, 'marks' => $i === 5 ? 2 : 1, 'status' => 'active']);
        }
        // 17 right, the 2-mark one among them: was 17 of 21 = 16.19/20.
        $a = DB::table('exam_attempts')->insertGetId(['exam_id' => $exam, 'student_id' => 1, 'status' => 'completed', 'total_score' => 16.19, 'percentage' => 80.95]);
        foreach ($qs as $n => $q) {
            DB::table('answers')->insert(['exam_attempt_id' => $a, 'question_id' => $q, 'marks_obtained' => $n < 16 ? ($n === 4 ? 2 : 1) : 0]);
        }
        DB::table('exam_submissions')->insert(['exam_id' => $exam, 'student_id' => 1, 'score' => 16.19]);

        // A paper weighted on purpose (half the questions 2 marks) is left alone.
        $weighted = DB::table('exams')->insertGetId(['subject_id' => 2, 'total_marks' => 20]);
        foreach (range(1, 20) as $i) {
            DB::table('questions')->insert(['exam_id' => $weighted, 'marks' => $i <= 10 ? 2 : 1, 'status' => 'active']);
        }

        (require base_path('database/migrations/tenant/2026_12_14_100005_fix_stray_cbt_question_marks.php'))->up();

        $this->assertEquals(20, DB::table('questions')->where('exam_id', $exam)->sum('marks'));
        $this->assertEquals(16, DB::table('exam_attempts')->where('id', $a)->value('total_score'));
        $this->assertEquals(80, DB::table('exam_attempts')->where('id', $a)->value('percentage'));
        $this->assertEquals(16, DB::table('exam_submissions')->where('exam_id', $exam)->value('score'));
        $this->assertEquals(30, DB::table('questions')->where('exam_id', $weighted)->sum('marks'));
    }
}
