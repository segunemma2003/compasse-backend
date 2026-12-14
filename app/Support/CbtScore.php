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
}
