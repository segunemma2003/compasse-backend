<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * A CBT is marked out of the exam's total (e.g. 20), whatever the questions add up to.
 * Questions worth 21 or 40 marks in all used to give 21/20 (105%) or 40/20: the raw marks
 * are now scaled down to the exam's total, and the percentage is out of that total.
 */
class CbtScore
{
    /** Sum of the marks of the exam's active questions. */
    public static function questionMarks(int $examId): float
    {
        return (float) DB::table('questions')->where('exam_id', $examId)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))->sum('marks');
    }

    /**
     * @return array{score: float, percentage: float}
     */
    public static function scale(float $raw, float $totalMarks, float $questionMarks): array
    {
        $raw = max(0, $raw);
        if ($totalMarks <= 0) {
            return ['score' => round($raw, 2), 'percentage' => $questionMarks > 0 ? round(min(1, $raw / $questionMarks) * 100, 2) : 0.0];
        }
        // Questions worth more than the paper (21 or 40 marks on a paper out of 20): scale down.
        // Questions worth less are left as marked, out of the paper's total, as before.
        $score = $questionMarks > $totalMarks ? $raw / $questionMarks * $totalMarks : $raw;
        $score = min($score, $totalMarks);

        return ['score' => round($score, 2), 'percentage' => round($score / $totalMarks * 100, 2)];
    }

    /** @return array{score: float, percentage: float} */
    public static function forExam(object $exam, float $raw): array
    {
        return self::scale($raw, (float) $exam->total_marks, self::questionMarks((int) $exam->id));
    }

    /**
     * Questions set to a different mark from the rest of the paper by mistake (e.g. 19 questions of
     * 1 mark and one of 2 on a paper of 20 questions out of 20, so 17 right became 16.19/20). When
     * every question but one or two has the same mark and that mark times the number of questions is
     * the paper's total, those one or two are the slip. Returns [question id => the paper's mark].
     *
     * @return array<int, float>
     */
    public static function strayQuestionMarks(object $exam): array
    {
        $qs = DB::table('questions')->where('exam_id', $exam->id)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))->get(['id', 'marks']);
        $n = $qs->count();
        $total = (float) $exam->total_marks;
        if ($n < 5 || $total <= 0) {
            return [];
        }
        $usual = (float) $qs->countBy(fn ($q) => (string) (float) $q->marks)->sortDesc()->keys()->first();
        if ($usual <= 0 || abs($usual * $n - $total) > 0.005) {
            return [];
        }
        $odd = $qs->filter(fn ($q) => abs((float) $q->marks - $usual) > 0.005);
        if ($odd->isEmpty() || $odd->count() > 2) {
            return [];
        }

        return $odd->mapWithKeys(fn ($q) => [(int) $q->id => $usual])->all();
    }

    /**
     * Mark the exam's finished attempts again from their answers, out of the exam's total, and
     * carry the new score to the mark sheet (exam_submissions / results) where it still holds the
     * old CBT figure: a score the teacher changed is left alone. Returns the attempts changed.
     */
    public static function rescoreExam(object $exam): int
    {
        $qm = self::questionMarks((int) $exam->id);
        $total = (float) $exam->total_marks;
        if ($qm <= 0) {
            return 0;
        }
        $hasResults = \Illuminate\Support\Facades\Schema::hasTable('results');
        $changed = 0;
        $attempts = DB::table('exam_attempts')->where('exam_id', $exam->id)
            ->whereIn('status', ['completed', 'submitted', 'graded', 'time_expired'])->orderBy('id')->get();
        foreach ($attempts as $a) {
            $raw = (float) DB::table('answers')->where('exam_attempt_id', $a->id)->sum('marks_obtained');
            ['score' => $score, 'percentage' => $pct] = self::scale($raw, $total, $qm);
            $old = $a->total_score;
            if ($old !== null && abs((float) $old - $score) < 0.005 && abs((float) $a->percentage - $pct) < 0.005) {
                continue;
            }
            $changed++;
            DB::table('exam_attempts')->where('id', $a->id)->update(['total_score' => $score, 'percentage' => $pct]);

            $stale = fn ($v) => $v === null || abs((float) $v - $raw) < 0.005 || ($old !== null && abs((float) $v - (float) $old) < 0.005);
            $sub = DB::table('exam_submissions')->where('exam_id', $exam->id)->where('student_id', $a->student_id)->first();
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

        return $changed;
    }

    /** A question's mark changed: answers to it keep their share of the mark (right = full mark). */
    public static function remarkAnswers(int $questionId, float $was, float $now): void
    {
        if ($was <= 0 || abs($was - $now) < 0.005) {
            return;
        }
        DB::table('answers')->where('question_id', $questionId)->where('marks_obtained', '>', 0)
            ->update(['marks_obtained' => DB::raw('ROUND((CASE WHEN marks_obtained > '.$was.' THEN '.$was.' ELSE marks_obtained END) * '.($now / $was).', 2)')]);
    }
}
