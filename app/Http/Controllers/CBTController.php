<?php

namespace App\Http\Controllers;

use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\Question;
use App\Models\Answer;
use App\Models\Student;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use App\Services\FileUploadService;
use App\Support\ExamScoreSync;

class CBTController extends Controller
{
    /**
     * Start CBT exam
     */
    public function start(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'exam_id' => 'required|exists:exams,id',
            'student_id' => 'required|exists:students,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors()
            ], 422);
        }

        try {
            $exam = Exam::findOrFail($request->exam_id);

            // Check if exam is CBT
            if (!$exam->isCBT()) {
                return response()->json([
                    'error' => 'This exam is not a CBT exam'
                ], 400);
            }

            // Reopened / reset by the school for this student: allowed even outside the exam window.
            $reopened = CbtResetController::reopened((int) $exam->id, (int) $request->student_id);

            // Check if exam is active
            if (!$exam->isActive() && ! $reopened) {
                return response()->json([
                    'error' => 'This exam is not currently active'
                ], 400);
            }

            // Check if student is in the class this exam was set for
            // (the exam_students pivot table referenced by Exam::students() doesn't exist in the schema,
            // so class_id is the actual source of truth used everywhere else in this app)
            $student = Student::find($request->student_id);
            if (!$student || $student->class_id !== $exam->class_id) {
                return response()->json([
                    'error' => 'Student is not enrolled in this exam'
                ], 403);
            }

            $ownId = $this->ownStudentId($request->user());
            if ($ownId !== null && $ownId !== (int) $request->student_id) {
                return $this->forbiddenResponse('You can only start exams for yourself.');
            }

            // Check if student already has an attempt
            $existingAttempt = ExamAttempt::where('exam_id', $exam->id)
                                        ->where('student_id', $request->student_id)
                                        ->where('status', 'in_progress')
                                        ->first();

            if ($existingAttempt) {
                if (! $existingAttempt->started_at) {   // reset by the school: the clock starts now
                    $existingAttempt->update(['started_at' => now(), 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
                }
                return response()->json($this->buildStartPayload($exam, $existingAttempt));
            }

            // Already sat it: only the school can let them sit it again (Reset).
            if (ExamAttempt::where('exam_id', $exam->id)->where('student_id', $request->student_id)->whereIn('status', ['completed', 'time_expired'])->exists()) {
                return response()->json(['error' => 'You have already taken this exam. If something went wrong, ask the school to reset it.'], 403);
            }

            // Create new attempt
            $attempt = ExamAttempt::create([
                'exam_id' => $exam->id,
                'student_id' => $request->student_id,
                'started_at' => now(),
                'status' => 'in_progress',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return response()->json($this->buildStartPayload($exam, $attempt));

        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Failed to start CBT exam',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Submit answer for a question
     */
    public function submitAnswer(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'attempt_id'  => 'required|exists:exam_attempts,id',
            'question_id' => 'required|exists:questions,id',
            // answer_text  → for essay / open-ended questions (plain string)
            // answer_data  → for MCQ / T-F / fill_blank (array of selected option texts)
            // At least one must be present
            'answer_text' => 'nullable|string',
            'answer_data' => 'nullable|array',
            'time_taken'  => 'nullable|integer|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'messages' => $validator->errors()], 422);
        }

        if (empty($request->answer_text) && empty($request->answer_data)) {
            return response()->json(['error' => 'Provide answer_text (essay) or answer_data (MCQ/T-F)'], 422);
        }

        try {
            $attempt  = ExamAttempt::findOrFail($request->attempt_id);
            $question = Question::findOrFail($request->question_id);

            if ($denied = $this->authorizeAttempt($request, $attempt)) {
                return $denied;
            }

            if (!$attempt->isInProgress()) {
                return response()->json(['error' => 'Exam attempt is not in progress'], 400);
            }

            $attempt->loadMissing('exam');
            if (!$attempt->canAccessQuestions()) {
                return response()->json(['error' => 'Complete identity verification before answering questions'], 403);
            }

            // A short grace period so answers already in flight when the clock hits zero still count.
            if ($attempt->getTimeRemainingSeconds() < -30) {
                $attempt->update(['status' => 'time_expired', 'completed_at' => now()]);
                $this->scoreExpired($attempt);
                return response()->json(['error' => 'Time has expired'], 400);
            }

            $isEssay      = $question->question_type === 'essay';
            $answerText   = $request->answer_text ?? null;
            // For essay, store the text as a single-element array in answer_data too
            // so the data shape stays consistent with MCQ answers
            $answerData   = $request->answer_data ?? ($answerText ? [$answerText] : []);

            $answer = Answer::updateOrCreate(
                [
                    'exam_attempt_id' => $attempt->id,
                    'question_id'     => $question->id,
                    'student_id'      => $attempt->student_id,
                ],
                [
                    'answer_text'        => $answerText,
                    'answer_data'        => $answerData,
                    'time_taken_seconds' => $request->time_taken ?? 0,
                ] + ($isEssay ? ['is_correct' => null, 'marks_obtained' => null] : [])  // essays wait for the teacher
            );

            // Auto-grade objective types; essay is left for teacher review
            if (!$isEssay) {
                $answer->autoGrade();
            }

            return response()->json([
                'message'        => 'Answer submitted',
                'question_type'  => $question->question_type,
                'needs_grading'  => $isEssay,
                'is_correct'     => $isEssay ? null : $answer->is_correct,
                'time_remaining' => $attempt->getTimeRemaining(),
                'time_remaining_seconds' => $attempt->getTimeRemainingSeconds(),
            ]);

        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to submit answer', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Submit complete exam
     */
    public function submit(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'attempt_id' => 'required|exists:exam_attempts,id',
            // Why the exam ended when the student did not press Submit, e.g. left_page.
            'ended_reason' => 'nullable|string|in:left_page,time_up',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors()
            ], 422);
        }

        try {
            $attempt = ExamAttempt::findOrFail($request->attempt_id);

            if ($denied = $this->authorizeAttempt($request, $attempt)) {
                return $denied;
            }
            if ($request->filled('ended_reason') && $attempt->isInProgress()) {
                // Kept with the proctoring record so the teacher sees why the attempt closed.
                $log = $attempt->proctor_snapshots ?? [];
                $log[] = ['type' => 'ended', 'reason' => $request->ended_reason, 'at' => now()->toIso8601String(),
                    'note' => $request->ended_reason === 'left_page' ? 'Ended automatically: the student left the exam page' : 'Time up'];
                $attempt->update(['proctor_snapshots' => $log]);
            }

            // In progress, or timed out but not yet scored (the clock ran out before the student pressed submit).
            if (!$attempt->isInProgress() && $attempt->status !== 'time_expired') {
                return response()->json([
                    'error' => 'Exam attempt is not in progress'
                ], 400);
            }

            DB::beginTransaction();

            // Calculate total score
            // Raw marks scaled to the exam's total (questions adding up to 21 or 40 on a paper out of 20).
            $raw = (float) $attempt->answers()->sum('marks_obtained');
            $totalMarks = (float) $attempt->exam->total_marks;
            ['score' => $totalScore, 'percentage' => $percentage] = \App\Support\CbtScore::forExam($attempt->exam, $raw);

            // Update attempt
            $attempt->update([
                'status' => 'completed',
                'completed_at' => now(),
                'total_score' => $totalScore,
                'percentage' => $percentage,
                'time_taken_minutes' => $attempt->getDurationInMinutes(),
            ]);

            // Mirror to exam_submissions (used by result generation) + legacy results table
            ExamScoreSync::write(
                examId: (int) $attempt->exam_id,
                studentId: (int) $attempt->student_id,
                subjectId: (int) $attempt->exam->subject_id,
                score: (float) $totalScore,
                totalMarks: (float) $totalMarks,
                grade: $this->calculateGrade($percentage),
            );

            DB::commit();

            return response()->json([
                'message' => 'Exam submitted successfully',
                'attempt' => $attempt,
                'score_breakdown' => $attempt->getScoreBreakdown()
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'error' => 'Failed to submit exam',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * List CBT exams available to the authenticated student (their own class only)
     */
    public function availableExams(Request $request): JsonResponse
    {
        $studentId = $this->ownStudentId($request->user());
        if (! $studentId && $request->user()?->role === 'student') {
            $request->user()->loadMissing('student');
            $studentId = $request->user()->student?->id;
        }
        $student = $studentId ? Student::find($studentId) : null;

        if (!$student) {
            return response()->json(['error' => 'Only students can view available exams'], 403);
        }

        $exams = Exam::where('class_id', $student->class_id)
            ->where('is_cbt', true)
            ->with('subject')
            ->withCount('questions')
            ->orderBy('start_date', 'desc')
            ->get()
            ->filter(fn (Exam $exam) => $exam->isActive() || CbtResetController::reopened((int) $exam->id, (int) $student->id));

        $attemptsByExam = ExamAttempt::where('student_id', $student->id)
            ->whereIn('exam_id', $exams->pluck('id'))
            ->orderByDesc('id')   // the latest attempt (a reset one has no started_at yet)
            ->get()
            ->groupBy('exam_id');

        $data = $exams->map(function (Exam $exam) use ($attemptsByExam) {
            $latestAttempt = $attemptsByExam->get($exam->id, collect())->first();

            return [
                'id' => $exam->id,
                'name' => $exam->name,
                'description' => $exam->description,
                'subject_name' => $exam->subject?->name,
                'duration_minutes' => $exam->duration_minutes,
                'total_marks' => $exam->total_marks,
                'passing_marks' => $exam->passing_marks,
                'questions_count' => $exam->questions_count,
                'start_date' => $exam->start_date,
                'end_date' => $exam->end_date,
                'attempt_id' => $latestAttempt?->id,
                'attempt_status' => $latestAttempt?->status,
            ];
        })->values();

        return response()->json(['exams' => $data]);
    }

    /**
     * Get exam questions (only when exam is published/active)
     */
    public function getQuestions(Request $request, Exam $exam): JsonResponse
    {
        if (!$exam->isCBT()) {
            return response()->json(['error' => 'This exam is not a CBT exam'], 400);
        }

        if ($exam->status !== 'active') {
            return response()->json(['error' => 'This exam has not been published yet'], 403);
        }

        $questions = $this->getExamQuestions($exam);

        return response()->json(['questions' => $questions]);
    }

    /**
     * Verify student identity (camera photo) before questions are released.
     */
    public function verifyIdentity(Request $request, ExamAttempt $attempt, FileUploadService $fileUploadService): JsonResponse
    {
        $denied = $this->authorizeAttempt($request, $attempt);
        if ($denied) {
            return $denied;
        }

        if (!$attempt->isInProgress()) {
            return response()->json(['error' => 'Exam attempt is not in progress'], 400);
        }

        $attempt->loadMissing('exam');
        if (!$attempt->requiresIdentityVerification()) {
            return response()->json([
                'message' => 'Identity verification is not required for this exam',
                'identity_verified' => true,
                'attempt' => $attempt,
            ]);
        }

        if ($attempt->isIdentityVerified()) {
            return response()->json([
                'message' => 'Identity already verified',
                'identity_verified' => true,
                'attempt' => $attempt,
            ]);
        }

        $validator = Validator::make($request->all(), [
            'identity_photo_url' => 'nullable|string|max:2048',
            'photo' => 'nullable|image|max:5120',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'messages' => $validator->errors()], 422);
        }

        $photoUrl = $request->input('identity_photo_url');

        if ($request->hasFile('photo')) {
            $upload = $fileUploadService->uploadFile(
                $request->file('photo'),
                'cbt/identity/' . $attempt->exam_id
            );
            $photoUrl = $upload['url'] ?? null;
        }

        if (empty($photoUrl)) {
            return response()->json(['error' => 'Provide a captured photo (photo file or identity_photo_url)'], 422);
        }

        $attempt->update([
            'identity_photo_url' => $photoUrl,
            'identity_verified_at' => now(),
        ]);

        return response()->json([
            'message' => 'Identity verified',
            'identity_verified' => true,
            'attempt' => $attempt->fresh(),
        ]);
    }

    /**
     * Get questions for an in-progress attempt (after identity verification when required).
     */
    public function getAttemptQuestions(Request $request, ExamAttempt $attempt): JsonResponse
    {
        $denied = $this->authorizeAttempt($request, $attempt);
        if ($denied) {
            return $denied;
        }

        $attempt->loadMissing('exam');
        $exam = $attempt->exam;

        if (!$exam || !$exam->isCBT()) {
            return response()->json(['error' => 'Invalid CBT attempt'], 400);
        }

        if (!$attempt->canAccessQuestions()) {
            return response()->json([
                'error' => 'Identity verification required',
                'identity_verified' => false,
                'cbt_settings' => $exam->getCBTSettings(),
            ], 403);
        }

        if ($attempt->hasTimeExpired()) {
            $attempt->update(['status' => 'time_expired', 'completed_at' => now()]);
            $this->scoreExpired($attempt);
            return response()->json(['error' => 'Time has expired'], 400);
        }

        return response()->json([
            'questions' => $this->getExamQuestions($exam),
            'time_remaining' => $attempt->getTimeRemaining(),
            'time_remaining_seconds' => $attempt->getTimeRemainingSeconds(),
            'cbt_settings' => $exam->getCBTSettings(),
            'answers' => $attempt->answers()->get(['question_id', 'answer_text', 'answer_data']),
        ]);
    }

    /**
     * Optional periodic proctor snapshot during the exam.
     */
    public function proctorSnapshot(Request $request, ExamAttempt $attempt, FileUploadService $fileUploadService): JsonResponse
    {
        $denied = $this->authorizeAttempt($request, $attempt);
        if ($denied) {
            return $denied;
        }

        if (!$attempt->isInProgress() || !$attempt->canAccessQuestions()) {
            return response()->json(['error' => 'Exam session not active'], 400);
        }

        $validator = Validator::make($request->all(), [
            'photo' => 'required|image|max:5120',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'messages' => $validator->errors()], 422);
        }

        $upload = $fileUploadService->uploadFile(
            $request->file('photo'),
            'cbt/proctor/' . $attempt->exam_id . '/' . $attempt->id
        );

        $snapshots = $attempt->proctor_snapshots ?? [];
        $snapshots[] = [
            'url' => $upload['url'] ?? null,
            'captured_at' => now()->toIso8601String(),
        ];
        $attempt->update(['proctor_snapshots' => $snapshots]);

        return response()->json(['message' => 'Snapshot recorded']);
    }

    /**
     * Get exam attempt status
     */
    public function getAttemptStatus(Request $request, ExamAttempt $attempt): JsonResponse
    {
        $denied = $this->authorizeAttempt($request, $attempt);
        if ($denied) {
            return $denied;
        }

        $attempt->loadMissing('exam');

        return response()->json([
            'attempt' => $attempt,
            'identity_verified' => $attempt->isIdentityVerified(),
            'cbt_settings' => $attempt->exam?->getCBTSettings(),
            'time_remaining' => $attempt->getTimeRemaining(),
            'time_remaining_seconds' => $attempt->getTimeRemainingSeconds(),
            'score_breakdown' => $attempt->getScoreBreakdown(),
            'answers' => $attempt->answers()->with('question')->get()
        ]);
    }

    /**
     * Get exam questions for CBT
     */
    /**
     * The clock ran out before the student pressed submit: score what they answered so the
     * result and the CBT report have a mark (submit can still finish it within the grace period).
     */
    protected function scoreExpired(ExamAttempt $attempt): void
    {
        try {
            $attempt->loadMissing('exam');
            $raw = (float) $attempt->answers()->sum('marks_obtained');
            ['score' => $score, 'percentage' => $pct] = \App\Support\CbtScore::forExam($attempt->exam, $raw);
            $attempt->update(['total_score' => $score, 'percentage' => $pct, 'time_taken_minutes' => $attempt->getDurationInMinutes()]);
            ExamScoreSync::write(
                examId: (int) $attempt->exam_id, studentId: (int) $attempt->student_id, subjectId: (int) $attempt->exam->subject_id,
                score: (float) $score, totalMarks: (float) $attempt->exam->total_marks, grade: $this->calculateGrade($pct),
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }

    protected function getExamQuestions(Exam $exam)
    {
        return $exam->questions()
                   ->where('status', 'active')
                   ->select(['id', 'question_text', 'question_type', 'marks', 'time_limit_seconds', 'options', 'difficulty_level', 'media_url'])
                   ->orderBy('id')
                   ->get();
    }

    protected function buildStartPayload(Exam $exam, ExamAttempt $attempt): array
    {
        $attempt->loadMissing('exam');
        $settings = $exam->getCBTSettings();
        $includeQuestions = $attempt->canAccessQuestions();

        return [
            'message' => 'CBT exam session',
            'attempt' => $attempt,
            'exam' => $exam,
            'cbt_settings' => $settings,
            'identity_verified' => $attempt->isIdentityVerified(),
            'questions' => $includeQuestions ? $this->getExamQuestions($exam) : [],
            'time_remaining' => $attempt->getTimeRemaining(),
            'time_remaining_seconds' => $attempt->getTimeRemainingSeconds(),
        ];
    }

    protected function authorizeAttempt(Request $request, ExamAttempt $attempt): ?JsonResponse
    {
        $ownId = $this->ownStudentId($request->user());
        if ($ownId !== null && $ownId !== (int) $attempt->student_id) {
            return $this->forbiddenResponse('You can only access your own exam attempts.');
        }

        return null;
    }

    /**
     * Calculate grade based on percentage
     */
    protected function calculateGrade(float $percentage): string
    {
        if ($percentage >= 90) return 'A+';
        if ($percentage >= 80) return 'A';
        if ($percentage >= 70) return 'B+';
        if ($percentage >= 60) return 'B';
        if ($percentage >= 50) return 'C';
        if ($percentage >= 40) return 'D';
        return 'F';
    }
}
