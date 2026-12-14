<?php

use App\Support\CbtScore;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Many CBT papers had one question (sometimes two) set to 2 marks by mistake while every other
 * question is 1 mark and the paper is out of the number of questions (20 questions, out of 20).
 * The questions then added up to 21, so 17 right came out as 16.19/20. Those questions are set
 * back to the paper's mark, the answers to them re-marked, and the exam's scores marked again.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['exams', 'questions', 'exam_attempts', 'answers', 'exam_submissions'] as $t) {
            if (! Schema::hasTable($t)) {
                return;
            }
        }
        foreach (DB::table('exams')->where('is_cbt', true)->get(['id', 'total_marks']) as $exam) {
            $fix = CbtScore::strayQuestionMarks($exam);
            if (! $fix) {
                continue;
            }
            foreach ($fix as $qid => $marks) {
                $was = (float) DB::table('questions')->where('id', $qid)->value('marks');
                DB::table('questions')->where('id', $qid)->update(['marks' => $marks, 'updated_at' => now()]);
                CbtScore::remarkAnswers((int) $qid, $was, (float) $marks);
            }
            CbtScore::rescoreExam($exam);
        }
    }

    public function down(): void
    {
    }
};
