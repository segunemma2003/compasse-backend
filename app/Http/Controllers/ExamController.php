<?php

namespace App\Http\Controllers;

use App\Models\Answer;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\Question;
use App\Models\School;
use App\Models\Teacher;
use App\Services\CacheService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class ExamController extends Controller
{
    protected $cacheService;

    public function __construct(CacheService $cacheService)
    {
        $this->cacheService = $cacheService;
    }

    /**
     * Get all exams
     */
    public function index(Request $request): JsonResponse
    {
        try {
            // Cache key includes the caller's id — otherwise a cached response
            // scoped to one teacher's subjects could be served to another
            // teacher who happens to send the same query params.
            $cacheKey = "exams:list:" . Auth::id() . ':' . md5(serialize($request->all()));
            $cached = $this->cacheService->get($cacheKey);

            if ($cached) {
                return response()->json($cached);
            }

            $query = Exam::query();

            // Route middleware only checks the caller has *some* teacher-tier
            // role — without this, any teacher sees every subject's exams by
            // just not passing a subject_id/class_id filter. Class-wide
            // visibility is limited to classes the caller is literally the
            // class teacher of (see classTeacherOnlyClassIds() docblock).
            $subjectIds = $this->accessibleSubjectIds($request->user());
            if ($subjectIds !== null) {
                $classIds = $this->classTeacherOnlyClassIds($request->user());
                if (empty($subjectIds) && empty($classIds)) {
                    $response = ['exams' => ['data' => [], 'current_page' => 1, 'per_page' => 15, 'total' => 0]];
                    $this->cacheService->set($cacheKey, $response, 300);
                    return response()->json($response);
                }
                $query->where(function ($q) use ($subjectIds, $classIds) {
                    if (! empty($subjectIds)) {
                        $q->orWhereIn('subject_id', $subjectIds);
                    }
                    if (! empty($classIds)) {
                        $q->orWhereIn('class_id', $classIds);
                    }
                });
            }

        if ($request->has('class_id')) {
            $query->where('class_id', $request->class_id);
        }

        if ($request->has('subject_id')) {
            $query->where('subject_id', $request->subject_id);
        }

        if ($request->has('teacher_id')) {
            $query->where('teacher_id', $request->teacher_id);
        }

        if ($request->has('type')) {
            $query->where('type', $request->type);
        }

        if ($request->has('is_cbt')) {
            $query->where('is_cbt', $request->boolean('is_cbt'));
        }

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        if ($request->has('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%");
            });
        }

        // Scope to exam-only questions (shared table also holds assignment/CA questions)
        // Subject and class for the CBT list (they showed as — without them).
        $exams = $query->with(['subject:id,name,class_id', 'class:id,name'])
                      ->withCount(['questions as questions_count' => fn($q) => $q->whereNotNull('exam_id')])
                      ->orderBy('created_at', 'desc')
                      ->paginate($request->get('per_page', 15));

        $exams->getCollection()->transform(function (Exam $exam) {
            $exam->setAttribute('title', $exam->name);
            $exam->setAttribute('pass_mark', $exam->passing_marks);
            return $exam;
        });

        $response = ['exams' => $exams];
        $this->cacheService->set($cacheKey, $response, 300);
        return response()->json($response);

        } catch (\Exception $e) {
            Log::error('ExamController@index failed', [
                'error'   => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);
            return response()->json([
                'error'   => 'Failed to load exams: ' . $e->getMessage(),
                'exams'   => ['data' => [], 'current_page' => 1, 'per_page' => 15, 'total' => 0],
            ], 500);
        }
    }

    /**
     * Get exam details
     */
    public function show(Request $request, Exam $exam): JsonResponse
    {
        if ($denied = $this->assertCanManageExam($request->user(), $exam)) {
            return $denied;
        }

        $cacheKey = "exam:{$exam->id}:details";
        $cached = $this->cacheService->get($cacheKey);

        if ($cached) {
            return response()->json($cached);
        }

        $exam->load(['subject', 'class', 'teacher', 'term', 'academicYear', 'questions']);
        $exam->setAttribute('title', $exam->name);
        $exam->setAttribute('pass_mark', $exam->passing_marks);

        $response = [
            'exam' => $exam,
            'statistics' => $this->getExamStatistics($exam),
        ];

        $this->cacheService->set($cacheKey, $response, 600); // 10 minutes cache

        return response()->json($response);
    }

    /**
     * Create new exam
     */
    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'cbt.manage')) {
            return $denied;
        }

        $validator = Validator::make($request->all(), [
            'subject_id' => 'required|exists:subjects,id',
            'class_id' => 'required|exists:classes,id',
            'teacher_id' => 'nullable|exists:teachers,id',
            'term_id' => 'required|exists:terms,id',
            'academic_year_id' => 'required|exists:academic_years,id',
            'name' => 'nullable|string|max:255',
            'title' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'instructions' => 'nullable|string',
            'type' => 'nullable|in:quiz,test,exam,assignment',
            'duration_minutes' => 'required|integer|min:1|max:480',
            'total_marks' => 'required|numeric|min:1',
            'passing_marks' => 'nullable|numeric|min:0',
            'pass_mark' => 'nullable|numeric|min:0',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'is_cbt' => 'boolean',
            'cbt_settings' => 'nullable|array',
            'question_settings' => 'nullable|array',
            'grading_settings' => 'nullable|array',
            'security_settings' => 'nullable|array',
            'status' => 'nullable|in:draft,active,completed,cancelled',
            'shuffle_questions' => 'boolean',
            'shuffle_options' => 'boolean',
            'show_result_immediately' => 'boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors()
            ], 422);
        }

        // A teacher may only create exams for a subject/class they're
        // actually assigned to — the validation above only checks the ids
        // exist, not that the caller has any relationship to them.
        $subjectIds = $this->accessibleSubjectIds($request->user());
        if ($subjectIds !== null && ! in_array((int) $request->subject_id, $subjectIds, true)
            && ! in_array((int) $request->class_id, $this->classTeacherOnlyClassIds($request->user()), true)) {
            return $this->forbiddenResponse('You are not assigned to this subject or class.');
        }

        $school = School::first();
        if (! $school) {
            return response()->json(['error' => 'School not found'], 400);
        }

        $name = $request->input('name') ?: $request->input('title');
        if (! $name) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => ['name' => ['Exam title or name is required.']],
            ], 422);
        }

        $teacherId = Teacher::where('user_id', Auth::id())->value('id');
        if (! $teacherId && $request->filled('teacher_id')) {
            $teacherId = (int) $request->teacher_id;
        }
        if (! $teacherId) {
            $teacherId = Teacher::where('school_id', $school->id)->orderBy('id')->value('id');
        }
        if (! $teacherId) {
            return response()->json([
                'error' => 'No teacher record',
                'message' => 'Create a teacher profile or add teachers before creating exams.',
            ], 422);
        }

        $passing = $request->input('passing_marks');
        if ($passing === null && $request->has('pass_mark')) {
            $passing = $request->input('pass_mark');
        }
        if ($passing === null) {
            $passing = 0;
        }
        if ((float) $passing > (float) $request->total_marks) {
            return response()->json(['error' => 'Validation failed', 'message' => "The pass mark ({$passing}) cannot be more than the total mark ({$request->total_marks}).",
                'messages' => ['passing_marks' => ['The pass mark cannot be more than the total mark.']]], 422);
        }

        $status = $request->input('status', 'draft');
        if ($status === 'published') {
            $status = 'active';
        }

        $start = $request->input('start_date');
        $end = $request->input('end_date');
        if (! $start) {
            $start = now();
        } else {
            $start = \Carbon\Carbon::parse($start);
        }
        if (! $end) {
            $end = $start->copy()->addYear();
        } else {
            $end = \Carbon\Carbon::parse($end);
        }

        $description = $request->input('description');
        if ($request->filled('instructions')) {
            $extra = trim((string) $request->input('instructions'));
            $description = $description ? trim($description."\n\n".$extra) : $extra;
        }

        $isCbt = $request->boolean('is_cbt', true);

        $cbtSettings = $request->input('cbt_settings', []);
        if (! is_array($cbtSettings)) {
            $cbtSettings = [];
        }
        if ($request->has('shuffle_questions')) {
            $cbtSettings['shuffle_questions'] = $request->boolean('shuffle_questions');
        }
        if ($request->has('shuffle_options')) {
            $cbtSettings['shuffle_options'] = $request->boolean('shuffle_options');
        }
        if ($request->has('show_result_immediately')) {
            $cbtSettings['show_result_immediately'] = $request->boolean('show_result_immediately');
        }
        if ($request->has('require_camera_id')) {
            $cbtSettings['require_camera_id'] = $request->boolean('require_camera_id');
            $cbtSettings['live_proctor_enabled'] = $request->boolean('require_camera_id');
        }

        try {
            $exam = Exam::create([
                'school_id' => $school->id,
                'subject_id' => $request->subject_id,
                'class_id' => $request->class_id,
                'term_id' => $request->term_id,
                'academic_year_id' => $request->academic_year_id,
                'name' => $name,
                'description' => $description,
                'type' => $request->input('type', 'exam'),
                'duration_minutes' => $request->duration_minutes,
                'total_marks' => $request->total_marks,
                'passing_marks' => $passing,
                'start_date' => $start,
                'end_date' => $end,
                'is_cbt' => $isCbt,
                'cbt_settings' => $cbtSettings ?: null,
                'status' => $status,
                'created_by' => $teacherId,
            ]);

            $this->cacheService->invalidateByPattern('exams:*');

            $exam->load(['subject', 'class', 'teacher']);
            $exam->setAttribute('title', $exam->name);
            $exam->setAttribute('pass_mark', $exam->passing_marks);

            return response()->json([
                'message' => 'Exam created successfully',
                'exam' => $exam,
            ], 201);

        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Failed to create exam',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update exam
     */
    public function update(Request $request, Exam $exam): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'cbt.manage')) {
            return $denied;
        }
        if ($denied = $this->assertCanManageExam($request->user(), $exam)) {
            return $denied;
        }

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'duration_minutes' => 'sometimes|integer|min:1|max:480',
            'total_marks' => 'sometimes|numeric|min:1',
            'passing_marks' => 'sometimes|numeric|min:0',
            'start_date' => 'sometimes|date',
            'end_date' => 'sometimes|date|after:start_date',
            'cbt_settings' => 'nullable|array',
            'question_settings' => 'nullable|array',
            'grading_settings' => 'nullable|array',
            'security_settings' => 'nullable|array',
            'status' => 'sometimes|in:draft,active,completed,cancelled,published',
            'title' => 'sometimes|string|max:255',
            'pass_mark' => 'sometimes|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors()
            ], 422);
        }

        try {
            $data = $request->only([
                'name', 'description', 'duration_minutes', 'total_marks', 'passing_marks',
                'start_date', 'end_date', 'cbt_settings', 'question_settings', 'grading_settings', 'security_settings',
                'status',
            ]);
            if ($request->filled('title')) {
                $data['name'] = $request->title;
            }
            if ($request->has('pass_mark')) {
                $data['passing_marks'] = $request->pass_mark;
            }
            if (($data['status'] ?? '') === 'published') {
                $data['status'] = 'active';
            }
            // The exam form sends these as top-level flags; keep them in cbt_settings (they were dropped on edit).
            $settings = array_merge($exam->cbt_settings ?? [], is_array($data['cbt_settings'] ?? null) ? $data['cbt_settings'] : []);
            foreach (['shuffle_questions', 'shuffle_options', 'show_result_immediately', 'require_camera_id'] as $flag) {
                if ($request->has($flag)) {
                    $settings[$flag] = $request->boolean($flag);
                }
            }
            if ($request->has('require_camera_id')) {
                $settings['live_proctor_enabled'] = $request->boolean('require_camera_id');
            }
            $data['cbt_settings'] = $settings ?: null;
            $newTotal = (float) ($data['total_marks'] ?? $exam->total_marks);
            $newPass = (float) ($data['passing_marks'] ?? $exam->passing_marks);
            if ($newPass > $newTotal) {
                return response()->json(['error' => 'Validation failed', 'message' => "The pass mark ({$newPass}) cannot be more than the total mark ({$newTotal}).",
                    'messages' => ['passing_marks' => ['The pass mark cannot be more than the total mark.']]], 422);
            }
            $wasTotal = (float) $exam->total_marks;
            $exam->update(array_filter($data, fn ($v) => $v !== null));
            if ($exam->is_cbt && abs((float) $exam->total_marks - $wasTotal) > 0.005) {
                \App\Support\CbtScore::rescoreExam($exam->fresh());
            }

            // Clear cache
            $this->cacheService->invalidateExamCache($exam->id);

            $exam->refresh()->load(['subject', 'class', 'teacher']);
            $exam->setAttribute('title', $exam->name);
            $exam->setAttribute('pass_mark', $exam->passing_marks);

            return response()->json([
                'message' => 'Exam updated successfully',
                'exam' => $exam,
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Failed to update exam',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete exam
     */
    public function destroy(Request $request, Exam $exam): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'cbt.manage')) {
            return $denied;
        }
        if ($denied = $this->assertCanManageExam(Auth::user(), $exam)) {
            return $denied;
        }

        try {
            $exam->delete();

            // Clear cache
            $this->cacheService->invalidateExamCache($exam->id);

            return response()->json([
                'message' => 'Exam deleted successfully'
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Failed to delete exam',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Publish exam (students can now see it in CBT)
     */
    public function publish(Request $request, Exam $exam): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'cbt.manage')) {
            return $denied;
        }
        if ($denied = $this->assertCanManageExam(Auth::user(), $exam)) {
            return $denied;
        }

        try {
            $exam->update(['status' => 'active']);
            $this->cacheService->invalidateExamCache($exam->id);

            return response()->json([
                'message' => 'Exam published successfully',
                'exam' => $exam->refresh(),
            ]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to publish exam', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Revert exam to draft (hide from students)
     */
    public function unpublish(Request $request, Exam $exam): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'cbt.manage')) {
            return $denied;
        }
        if ($denied = $this->assertCanManageExam(Auth::user(), $exam)) {
            return $denied;
        }

        try {
            $exam->update(['status' => 'draft']);
            $this->cacheService->invalidateExamCache($exam->id);

            return response()->json([
                'message' => 'Exam moved back to draft',
                'exam' => $exam->refresh(),
            ]);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Failed to unpublish exam', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Show a single attempt with per-question answers (for teacher review).
     */
    public function attemptDetail(Exam $exam, int $attemptId): JsonResponse
    {
        if ($denied = $this->assertCanManageExam(Auth::user(), $exam)) {
            return $denied;
        }

        $attempt = $exam->attempts()->with(['student.user'])->findOrFail($attemptId);

        $answers = Answer::where('exam_attempt_id', $attempt->id)
            ->with(['question:id,question_text,question_type,options,correct_answer,marks'])
            ->get()
            ->map(fn($a) => [
                'answer_id'      => $a->id,
                'question_id'    => $a->question_id,
                'question_text'  => $a->question?->question_text,
                'question_type'  => $a->question?->question_type,
                'options'        => $a->question?->options,
                'correct_answer' => $a->question?->correct_answer,
                'full_marks'     => $a->question?->marks,
                'student_answer' => $a->answer_data,
                'answer_text'    => $a->answer_text,
                'is_correct'     => $a->is_correct,
                'marks_obtained' => $a->marks_obtained,
            ]);

        return response()->json([
            'attempt'  => $attempt,
            'answers'  => $answers,
            'summary'  => [
                'total_score'   => $attempt->total_score,
                'percentage'    => $attempt->percentage,
                'total_answers' => $answers->count(),
                'auto_graded'   => $answers->whereNotNull('is_correct')->count(),
                'needs_grading' => $answers->whereNull('is_correct')->count(),
            ],
        ]);
    }

    /**
     * Teacher overrides marks for one or more answers in an attempt.
     * Use this for essay questions or to correct an auto-grade.
     * Automatically recalculates the attempt total_score and percentage.
     *
     * Body: {
     *   "grades": [
     *     { "answer_id": 12, "marks_obtained": 4, "feedback": "Good explanation" },
     *     { "answer_id": 15, "marks_obtained": 2 }
     *   ]
     * }
     */
    public function gradeAttempt(Request $request, Exam $exam, int $attemptId): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'cbt.manage')) {
            return $denied;
        }
        if ($denied = $this->assertCanManageExam($request->user(), $exam)) {
            return $denied;
        }

        $attempt = $exam->attempts()->findOrFail($attemptId);

        $v = Validator::make($request->all(), [
            'grades'                  => 'required|array|min:1',
            'grades.*.answer_id'      => 'required|exists:answers,id',
            'grades.*.marks_obtained' => 'required|numeric|min:0',
            'grades.*.feedback'       => 'nullable|string',
        ]);

        if ($v->fails()) {
            return response()->json(['error' => 'Validation failed', 'messages' => $v->errors()], 422);
        }

        try {
            DB::beginTransaction();

            foreach ($request->grades as $g) {
                $answer = Answer::where('exam_attempt_id', $attempt->id)
                    ->findOrFail($g['answer_id']);

                $maxMarks = $answer->question?->marks ?? PHP_INT_MAX;
                if ($g['marks_obtained'] > $maxMarks) {
                    return response()->json([
                        'error' => "marks_obtained ({$g['marks_obtained']}) exceeds question max ({$maxMarks}) for answer #{$g['answer_id']}",
                    ], 422);
                }

                $answer->update([
                    'marks_obtained' => $g['marks_obtained'],
                    'is_correct'     => $g['marks_obtained'] > 0,
                    'answer_text'    => isset($g['feedback'])
                        ? ($answer->answer_text . "\n[Teacher feedback: " . $g['feedback'] . "]")
                        : $answer->answer_text,
                ]);
            }

            // Recalculate total score from all answers
            $raw = (float) Answer::where('exam_attempt_id', $attempt->id)->sum('marks_obtained');
            ['score' => $newTotal, 'percentage' => $newPct] = \App\Support\CbtScore::forExam($exam, $raw);

            $attempt->update([
                'total_score' => $newTotal,
                'percentage'  => $newPct,
            ]);
            // Marked essays count on the result too (the result used to keep the score before marking).
            if (in_array($attempt->status, ['completed', 'submitted', 'graded'], true)) {
                \App\Support\ExamScoreSync::write(
                    examId: (int) $exam->id, studentId: (int) $attempt->student_id, subjectId: (int) $exam->subject_id,
                    score: (float) $newTotal, totalMarks: (float) $exam->total_marks,
                );
            }

            DB::commit();

            $this->cacheService->invalidateExamCache($exam->id);

            return response()->json([
                'message'     => count($request->grades) . ' answer(s) graded',
                'attempt_id'  => $attempt->id,
                'total_score' => $newTotal,
                'percentage'  => $newPct,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Get exam questions
     */
    /**
     * List all questions for an exam (teacher view — includes options and correct answers).
     */
    public function questions(Exam $exam): JsonResponse
    {
        if ($denied = $this->assertCanManageExam(Auth::user(), $exam)) {
            return $denied;
        }

        $questions = $exam->questions()
            ->orderBy('id')
            ->get(['id', 'question_text', 'question_type', 'difficulty_level', 'marks',
                   'options', 'correct_answer', 'explanation', 'time_limit_seconds', 'status', 'media_url']);

        return response()->json([
            'exam'       => $exam->only(['id', 'name', 'total_marks', 'status', 'is_cbt', 'duration_minutes']),
            'questions'  => $questions,
            'total_marks_set' => $questions->sum('marks'),
        ]);
    }

    /**
     * Update a single exam question.
     */
    public function updateQuestion(Request $request, Exam $exam, int $questionId): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'cbt.manage')) {
            return $denied;
        }
        if ($denied = $this->assertCanManageExam($request->user(), $exam)) {
            return $denied;
        }

        $question = Question::where('exam_id', $exam->id)->findOrFail($questionId);

        $v = Validator::make($request->all(), [
            'question_text'      => 'sometimes|string',
            'question_type'      => 'sometimes|in:multiple_choice,true_false,essay,fill_blank,matching',
            'difficulty_level'   => 'nullable|in:easy,medium,hard',
            'marks'              => 'sometimes|numeric|min:0.1',
            'options'            => 'nullable|array',
            'options.*.text'     => 'required_with:options|string',
            'correct_answer'     => 'nullable|array',
            'explanation'        => 'nullable|string',
            'time_limit_seconds' => 'nullable|integer|min:10',
            'status'             => 'sometimes|in:active,inactive',
            'media_url'          => 'nullable|string',
        ]);

        if ($v->fails()) {
            return response()->json(['error' => 'Validation failed', 'messages' => $v->errors()], 422);
        }

        // Auto-build T/F options if not supplied
        if ($request->input('question_type') === 'true_false' && $request->missing('options')) {
            $request->merge(['options' => [['text' => 'True'], ['text' => 'False']]]);
        }

        $wasMarks = (float) $question->marks;
        $wasStatus = $question->status;
        $question->update($request->only([
            'question_text', 'question_type', 'difficulty_level', 'marks',
            'options', 'correct_answer', 'explanation', 'time_limit_seconds', 'status', 'media_url',
        ]));
        // A mark changed after pupils sat the paper: re-mark the answers and the scores (a question
        // left on 2 marks among 1-mark ones gave 16.19/20; correcting it gives 16/20).
        if (abs((float) $question->marks - $wasMarks) > 0.005 || $question->status !== $wasStatus) {
            \App\Support\CbtScore::remarkAnswers((int) $question->id, $wasMarks, (float) $question->marks);
            \App\Support\CbtScore::rescoreExam($exam->fresh());
        }

        $this->cacheService->invalidateExamCache($exam->id);

        return response()->json(['message' => 'Question updated', 'question' => $question->fresh()]);
    }

    /**
     * Delete a single exam question.
     */
    public function deleteQuestion(Request $request, Exam $exam, int $questionId): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'cbt.manage')) {
            return $denied;
        }
        if ($denied = $this->assertCanManageExam(Auth::user(), $exam)) {
            return $denied;
        }

        $question = Question::where('exam_id', $exam->id)->findOrFail($questionId);
        $question->delete();

        $this->cacheService->invalidateExamCache($exam->id);

        return response()->json(['message' => 'Question deleted']);
    }

    /**
     * Bulk-create exam questions from an uploaded CSV.
     *
     * Expected columns (header row required):
     * question_text, question_type, marks, option_a, option_b, option_c, option_d, correct_answer, explanation
     *
     * - question_type: multiple_choice | true_false | fill_blank | essay
     * - correct_answer: for multiple_choice pass the letter (A/B/C/D) of the correct option;
     *   for true_false pass True/False; for fill_blank pass the expected answer text; ignored for essay.
     */
    public function bulkUploadQuestions(Request $request, Exam $exam): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'cbt.manage')) {
            return $denied;
        }
        if ($denied = $this->assertCanManageExam($request->user(), $exam)) {
            return $denied;
        }

        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
        ]);

        $handle = fopen($request->file('file')->getRealPath(), 'r');
        if (! $handle) {
            return response()->json(['error' => 'Could not read uploaded file'], 422);
        }

        $header = fgetcsv($handle);
        if (! $header) {
            fclose($handle);
            return response()->json(['error' => 'File is empty'], 422);
        }
        // Strip the UTF-8 BOM Excel writes at the start of a saved CSV — left
        // on, the first header read as "\u{FEFF}question_text" and every row
        // failed "question_text is required".
        $header = array_map(fn ($h) => strtolower(trim(ltrim((string) $h, "\xEF\xBB\xBF"))), $header);

        $created = [];
        $errors = [];
        $rowNum = 1;

        DB::beginTransaction();
        try {
            while (($row = fgetcsv($handle)) !== false) {
                $rowNum++;
                if (count(array_filter($row, fn ($v) => trim((string) $v) !== '')) === 0) continue; // skip blank rows

                $data = array_combine($header, array_pad($row, count($header), null));
                $type = strtolower(trim($data['question_type'] ?? 'multiple_choice'));
                $text = trim($data['question_text'] ?? '');
                $marks = (float) ($data['marks'] ?? 1);

                if ($text === '') {
                    $errors[] = "Row {$rowNum}: question_text is required";
                    continue;
                }
                if (! in_array($type, ['multiple_choice', 'true_false', 'fill_blank', 'essay'], true)) {
                    $errors[] = "Row {$rowNum}: invalid question_type '{$type}'";
                    continue;
                }

                $options = null;
                $correctAnswer = [''];

                if ($type === 'multiple_choice') {
                    $letters = ['a' => 'option_a', 'b' => 'option_b', 'c' => 'option_c', 'd' => 'option_d'];
                    $opts = [];
                    foreach ($letters as $letter => $col) {
                        $val = trim($data[$col] ?? '');
                        if ($val !== '') $opts[$letter] = $val;
                    }
                    if (count($opts) < 2) {
                        $errors[] = "Row {$rowNum}: multiple_choice needs at least 2 options";
                        continue;
                    }
                    $correctLetter = strtolower(trim($data['correct_answer'] ?? ''));
                    if (! isset($opts[$correctLetter])) {
                        $errors[] = "Row {$rowNum}: correct_answer must match one of the supplied option letters";
                        continue;
                    }
                    $options = array_map(fn ($letter, $val) => [
                        'option_text' => $val,
                        'is_correct'  => $letter === $correctLetter,
                    ], array_keys($opts), array_values($opts));
                    $correctAnswer = [$opts[$correctLetter]];
                } elseif ($type === 'true_false') {
                    $ans = strtolower(trim($data['correct_answer'] ?? 'true'));
                    $correctAnswer = [$ans === 'false' ? 'False' : 'True'];
                } elseif ($type === 'fill_blank') {
                    $ans = trim($data['correct_answer'] ?? '');
                    if ($ans === '') {
                        $errors[] = "Row {$rowNum}: fill_blank needs a correct_answer";
                        continue;
                    }
                    $correctAnswer = [$ans];
                }

                $question = Question::create([
                    'exam_id'        => $exam->id,
                    'subject_id'     => $exam->subject_id,
                    'question_text'  => $text,
                    'question_type'  => $type,
                    'marks'          => $marks > 0 ? $marks : 1,
                    'difficulty_level' => 'medium',
                    'options'        => $options,
                    'correct_answer' => $correctAnswer,
                    'explanation'    => trim($data['explanation'] ?? '') ?: null,
                    'status'         => 'active',
                ]);

                $created[] = ['id' => $question->id, 'question_text' => $question->question_text];
            }

            fclose($handle);
            DB::commit();
        } catch (\Exception $e) {
            fclose($handle);
            DB::rollBack();
            return response()->json(['error' => 'Bulk upload failed', 'message' => $e->getMessage()], 500);
        }

        $this->cacheService->invalidateExamCache($exam->id);

        return response()->json([
            'message'         => count($created) . ' question(s) created' . (count($errors) ? ', ' . count($errors) . ' row(s) skipped' : ''),
            'created_count'   => count($created),
            'questions'       => $created,
            'errors'          => $errors,
        ], count($created) > 0 ? 201 : 422);
    }

    /**
     * Get exam attempts
     */
    public function attempts(Exam $exam): JsonResponse
    {
        if ($denied = $this->assertCanManageExam(Auth::user(), $exam)) {
            return $denied;
        }

        $attempts = $exam->attempts()
                         ->with(['student.user'])
                         ->orderBy('started_at', 'desc')
                         ->paginate(20);

        return response()->json([
            'exam' => $exam,
            'attempts' => $attempts
        ]);
    }

    /**
     * Get exam statistics
     */
    protected function getExamStatistics(Exam $exam): array
    {
        $attempts = $exam->attempts();
        $totalAttempts = $attempts->count();
        $completedAttempts = (clone $attempts)->where('status', 'completed')->count();
        $averageScore = (clone $attempts)->where('status', 'completed')->avg('total_score') ?? 0;

        return [
            'total_attempts' => $totalAttempts,
            'completed_attempts' => $completedAttempts,
            'pending_attempts' => $totalAttempts - $completedAttempts,
            'average_score' => round($averageScore, 2),
            'completion_rate' => $totalAttempts > 0 ? round(($completedAttempts / $totalAttempts) * 100, 2) : 0,
        ];
    }
}
