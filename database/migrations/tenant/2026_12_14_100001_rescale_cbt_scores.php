<?php

use App\Support\CbtScore;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CBT scores were the raw sum of question marks: a paper out of 20 whose questions add up to 21
 * or 40 gave 21/20 (105%). Re-score finished attempts out of the exam's total, and the marks the
 * results use (exam_submissions / results) where they still hold the old CBT figure — a score the
 * teacher changed on the mark sheet is left alone. Attempts that ran out of time unsubmitted get a score.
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
        $hasResults = Schema::hasTable('results');
        $exams = DB::table('exams')->where('is_cbt', true)->get(['id', 'subject_id', 'total_marks']);
        foreach ($exams as $exam) {
            $qm = CbtScore::questionMarks((int) $exam->id);
            $total = (float) $exam->total_marks;
            if ($qm <= 0) {
                continue;
            }
            $attempts = DB::table('exam_attempts')->where('exam_id', $exam->id)
                ->whereIn('status', ['completed', 'submitted', 'graded', 'time_expired'])->orderBy('id')->get();
            foreach ($attempts as $a) {
                $raw = (float) DB::table('answers')->where('exam_attempt_id', $a->id)->sum('marks_obtained');
                ['score' => $score, 'percentage' => $pct] = CbtScore::scale($raw, $total, $qm);
                $old = $a->total_score;
                if ($old !== null && abs((float) $old - $score) < 0.005 && abs((float) $a->percentage - $pct) < 0.005) {
                    continue;
                }
                DB::table('exam_attempts')->where('id', $a->id)->update(['total_score' => $score, 'percentage' => $pct]);

                $sub = DB::table('exam_submissions')->where('exam_id', $exam->id)->where('student_id', $a->student_id)->first();
                $stale = fn ($v) => $v === null || abs((float) $v - $raw) < 0.005 || ($old !== null && abs((float) $v - (float) $old) < 0.005);
                if (! $sub) {
                    DB::table('exam_submissions')->insert(['exam_id' => $exam->id, 'student_id' => $a->student_id, 'score' => $score,
                        'created_at' => now(), 'updated_at' => now()]);
                } elseif ($stale($sub->score)) {
                    DB::table('exam_submissions')->where('id', $sub->id)->update(['score' => $score, 'updated_at' => now()]);
                }
                if ($hasResults) {
                    $res = DB::table('results')->where('exam_id', $exam->id)->where('student_id', $a->student_id)->first();
                    if ($res && $stale($res->score)) {
                        DB::table('results')->where('id', $res->id)->update(['score' => $score, 'updated_at' => now()]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
    }
};
