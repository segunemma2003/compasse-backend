<?php

namespace App\Http\Controllers;

use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\Student;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When a CBT goes wrong for a student (power or network failure, submitted by mistake, a device
 * problem), the school's admin can:
 *  - restart: wipe the attempt and its score — the student sits the exam again from the start;
 *  - reopen:  let the student continue the same attempt, answers kept, with extra minutes.
 * Either works even after the exam's window has closed (for `hours_open` hours, default 24).
 */
class CbtResetController extends Controller
{
    public const ADMINS = ['super_admin', 'school_admin', 'principal', 'vice_principal', 'admin'];

    public static function ready(): bool
    {
        return Schema::hasColumn('exam_attempts', 'reopened_until');
    }

    /** POST /assessments/exams/{exam}/students/{studentId}/reset {mode: restart|reopen, extra_minutes?, hours_open?, reason?} */
    public function reset(Request $request, Exam $exam, int $studentId): JsonResponse
    {
        $u = $request->user();
        if (! in_array($u?->role, self::ADMINS, true) && ! $this->roleCan($request, 'cbt.reset')) {
            return $this->forbiddenResponse('Only the school admin can reset or reopen an exam.');
        }
        if (! self::ready()) {
            return response()->json(['error' => 'Exam reset is not set up for this school yet.'], 422);
        }
        $v = $request->validate([
            'mode' => 'required|in:restart,reopen',
            'extra_minutes' => 'nullable|integer|min:1|max:600',
            'hours_open' => 'nullable|integer|min:1|max:336',
            'reason' => 'nullable|string|max:500',
        ]);
        $student = Student::find($studentId);
        if (! $student) {
            return response()->json(['error' => 'Student not found'], 404);
        }
        $until = now()->addHours((int) ($v['hours_open'] ?? 24));
        $note = now()->format('j M Y H:i') . ' — ' . ($v['mode'] === 'restart' ? 'reset' : 'reopened') . ' by ' . $u->name
            . (! empty($v['reason']) ? ': ' . $v['reason'] : '');
        $attempts = ExamAttempt::where('exam_id', $exam->id)->where('student_id', $studentId)->orderByDesc('id')->get();

        if ($v['mode'] === 'reopen') {
            $last = $attempts->first();
            if (! $last) {
                return response()->json(['error' => 'This student has not started the exam — use "Start again" instead.'], 422);
            }
            $extra = (int) ($v['extra_minutes'] ?? 10);
            $duration = (int) ($exam->duration_minutes ?: $extra);
            $extra = min($extra, $duration);   // minutes left to continue with: at most the whole exam
            // The timer counts from started_at: put it back so exactly $extra minutes are left.
            $last->update([
                'status' => 'in_progress', 'completed_at' => null,
                'started_at' => now()->subSeconds(max(0, ($duration - $extra) * 60)),
                'reopened_until' => $until,
                'reset_note' => trim(($last->reset_note ? $last->reset_note . "\n" : '') . $note . " (+{$extra} min)"),
            ]);

            return response()->json(['message' => "Reopened: {$student->first_name} continues with {$extra} minute(s) left, answers kept.", 'attempt_id' => $last->id]);
        }

        DB::transaction(function () use ($attempts, $exam, $studentId, $until, $note) {
            foreach ($attempts as $a) {
                if ($a->status !== 'abandoned') {
                    $a->update(['status' => 'abandoned', 'reset_note' => trim(($a->reset_note ? $a->reset_note . "\n" : '') . $note)]);
                }
            }
            // The old score no longer counts on the result.
            if (Schema::hasTable('exam_submissions')) {
                DB::table('exam_submissions')->where('exam_id', $exam->id)->where('student_id', $studentId)->delete();
            }
            if (Schema::hasTable('results')) {
                DB::table('results')->where('exam_id', $exam->id)->where('student_id', $studentId)->delete();
            }
            // A fresh attempt; its clock starts when the student opens the exam.
            ExamAttempt::create(['exam_id' => $exam->id, 'student_id' => $studentId, 'status' => 'in_progress', 'started_at' => null,
                'reopened_until' => $until, 'reset_note' => $note]);
        });

        return response()->json(['message' => "Reset: {$student->first_name} can sit the exam again from the start (until " . $until->format('j M, H:i') . ').']);
    }

    /** The open attempt the school reopened for this student, if any (lets them in after the window closed). */
    public static function reopened(int $examId, int $studentId): ?ExamAttempt
    {
        if (! self::ready()) {
            return null;
        }

        return ExamAttempt::where('exam_id', $examId)->where('student_id', $studentId)->where('status', 'in_progress')
            ->whereNotNull('reopened_until')->where('reopened_until', '>', now())->latest('id')->first();
    }
}
