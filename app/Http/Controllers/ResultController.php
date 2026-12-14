<?php

namespace App\Http\Controllers;

use App\Models\StudentResult;
use App\Models\SubjectResult;
use App\Models\Student;
use App\Models\GradingSystem;
use App\Models\ResultConfiguration;
use App\Models\School;
use App\Models\Term;
use App\Support\ResultReportBuilder;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;

class ResultController extends Controller
{
    /**
     * Generate results for a class/student
     */
    public function generateResults(Request $request): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'result.manage')) {
            return $denied;
        }

        return $this->runGeneration($request);
    }

    /**
     * The generation itself (no permission check): also used to bring draft results up to date
     * when their scores or Result Settings changed after they were generated (ResultFreshness).
     */
    public function runGeneration(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'class_id' => 'required|exists:classes,id',
            'term_id' => 'required|exists:terms,id',
            'academic_year_id' => 'required|exists:academic_years,id',
            'result_type' => 'nullable|in:mid_term,end_term',
            'student_ids' => 'nullable|array', // If empty, generate for all students
            'student_ids.*' => 'exists:students,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors()
            ], 422);
        }

        try {
            // In tenant context, get the first (and only) school
            $school = School::first();

            if (!$school) {
                return response()->json(['error' => 'School not found'], 400);
            }

            $classRow = DB::table('classes')->where('id', $request->class_id)->first();
            if (! $classRow) {
                return response()->json(['error' => 'Class not found'], 404);
            }

            $sectionType = $classRow->section_type ?? 'primary';
            $resultType  = $this->resolveResultType($request);
            $resultConfig = ResultConfiguration::resolveFor($school->id, $sectionType, (int) $request->class_id);

            // No config for this section yet (common for schools that never visited Result
            // Configuration settings, or whose only config was for a different section) —
            // materialize the section's preset so Generate Results works out of the box
            // instead of hard-failing. Admins can still edit it afterward.
            if (! $resultConfig) {
                $resultConfig = ResultConfiguration::create(
                    ResultConfiguration::defaultFor($sectionType, $school->id)
                );
            }

            $gradingSystem = null;
            if ($resultConfig->grading_system_id) {
                $gradingSystem = GradingSystem::find($resultConfig->grading_system_id);
            }
            if (! $gradingSystem) {
                $gradingSystem = GradingSystem::where('school_id', $school->id)
                    ->where('is_default', true)
                    ->first();
            }

            $needsDefaultGradingScale = ! in_array($resultConfig->grade_style, ['remarks_only', 'percentage'], true);

            // Same reasoning as above: a letter/number grading style needs a grading system,
            // but nothing provisions one for a real (non-demo) school. Create the standard
            // scale on first use rather than blocking result generation.
            if ($needsDefaultGradingScale && ! $gradingSystem) {
                $gradingSystem = GradingSystem::create([
                    'school_id'        => $school->id,
                    'name'             => 'Standard Grading System',
                    'description'      => 'Default grading system',
                    'grade_boundaries' => [
                        ['min' => 90, 'max' => 100, 'grade' => 'A', 'remark' => 'Excellent'],
                        ['min' => 80, 'max' => 89,  'grade' => 'B', 'remark' => 'Very Good'],
                        ['min' => 70, 'max' => 79,  'grade' => 'C', 'remark' => 'Good'],
                        ['min' => 60, 'max' => 69,  'grade' => 'D', 'remark' => 'Fair'],
                        ['min' => 50, 'max' => 59,  'grade' => 'E', 'remark' => 'Pass'],
                        ['min' => 0,  'max' => 49,  'grade' => 'F', 'remark' => 'Fail'],
                    ],
                    'pass_mark'  => 50,
                    'is_default' => true,
                    'status'     => 'active',
                ]);

                if (! $resultConfig->grading_system_id) {
                    $resultConfig->update(['grading_system_id' => $gradingSystem->id]);
                }
            }

            // When a section config exists, blend CA and exam using configured weights (both inputs assumed 0–100).
            // Legacy tenants with no config keep additive ca_total + exam_score.
            $useWeightedBlend = $resultConfig !== null;
            $caWeight = $resultConfig ? (float) $resultConfig->ca_weight : 40.0;
            $examWeight = $resultConfig ? (float) $resultConfig->exam_weight : 60.0;
            if ($resultType === 'mid_term') {
                $examWeight = 0.0;
                $caWeight   = 100.0;
            }

            $commentsOnly = $resultConfig?->isCommentsOnly() ?? false;

            DB::beginTransaction();

            // Get students
            $studentsQuery = Student::where('class_id', $request->class_id);
            if ($request->has('student_ids') && !empty($request->student_ids)) {
                $studentsQuery->whereIn('id', $request->student_ids);
            }
            $students = $studentsQuery->get();

            if ($students->isEmpty()) {
                DB::rollBack();
                return response()->json(['error' => 'No students found'], 404);
            }

            // Students deleted from (or moved out of) the class keep no result here: they showed
            // as nameless rows and kept "out of 32" after three were deleted from a class of 32.
            if (empty($request->student_ids)) {
                $staleIds = DB::table('student_results')
                    ->where('class_id', $request->class_id)->where('term_id', $request->term_id)
                    ->where('academic_year_id', $request->academic_year_id)->where('result_type', $resultType)
                    ->whereNotIn('student_id', $students->pluck('id'))->pluck('id');
                if ($staleIds->isNotEmpty()) {
                    DB::table('subject_results')->whereIn('student_result_id', $staleIds)->delete();
                    DB::table('student_results')->whereIn('id', $staleIds)->delete();
                }
            }

            if ($commentsOnly) {
                $now = now()->toDateTimeString();
                $resultRows = $students->map(fn ($student) => [
                    'student_id'       => $student->id,
                    'class_id'         => $request->class_id,
                    'term_id'          => $request->term_id,
                    'academic_year_id' => $request->academic_year_id,
                    'result_type'      => $resultType,
                    'total_score'      => 0,
                    'average_score'    => 0,
                    'grade'            => null,
                    'status'           => 'draft',
                    'created_at'       => $now,
                    'updated_at'       => $now,
                ])->all();

                // Nothing is recalculated for comment-only results, so approved or published ones
                // stay as they are (regenerating used to send them back to draft).
                DB::table('student_results')->upsert(
                    $resultRows,
                    ['student_id', 'term_id', 'academic_year_id', 'result_type'],
                    ['class_id', 'updated_at']
                );

                DB::commit();
                \App\Support\ResultFreshness::markGenerated((int) $request->class_id, (int) $request->term_id, (int) $request->academic_year_id, $resultType);
                \App\Support\AuditLog::record('results', (int) $request->class_id, 'generated',
                    'Generated ' . ($resultType === 'mid_term' ? 'half-term' : 'end-of-term') . ' results — ' . ($classRow->name ?? 'a class'));

                return response()->json([
                    'message' => 'Comment-only results generated successfully',
                    'summary' => [
                        'total_students' => $students->count(),
                        'class_id' => $request->class_id,
                        'term_id' => $request->term_id,
                        'result_type' => $resultType,
                        'section_type' => $sectionType,
                        'comments_only' => true,
                    ],
                ]);
            }

            // Get subjects for the class
            $subjects = DB::table('subjects')
                ->where('class_id', $request->class_id)
                ->get();

            $studentIds  = $students->pluck('id');
            $subjectIds  = $subjects->pluck('id');

            // ── Pre-load ALL CA scores for these students/term in ONE query ──
            // Previously: 1 query per student per subject inside nested loops
            $allCaTotals = DB::table('ca_scores')
                ->join('continuous_assessments', 'ca_scores.continuous_assessment_id', '=', 'continuous_assessments.id')
                ->where('continuous_assessments.term_id', $request->term_id)
                // Mid-term results use only the CAs ticked "Mid-term" on the mark sheet.
                ->when($resultType === 'mid_term' && \Illuminate\Support\Facades\Schema::hasColumn('continuous_assessments', 'counts_for_mid_term'),
                    fn ($q) => $q->where('continuous_assessments.counts_for_mid_term', true))
                ->whereIn('ca_scores.student_id', $studentIds)
                ->whereIn('continuous_assessments.subject_id', $subjectIds)
                ->select(
                    'ca_scores.student_id',
                    'continuous_assessments.subject_id',
                    DB::raw('SUM(ca_scores.score) as ca_total')
                )
                ->groupBy('ca_scores.student_id', 'continuous_assessments.subject_id')
                ->get()
                ->groupBy('student_id')
                ->map(fn ($rows) => $rows->keyBy('subject_id'));

            // Highest possible CA per subject this term (the CAs' total marks), so a CA
            // marked out of 40 and an exam out of 60 are each scaled to 100 before weighting.
            $caMaxBySubject = DB::table('continuous_assessments')
                ->where('class_id', $request->class_id)
                ->where('term_id', $request->term_id)
                ->whereIn('subject_id', $subjectIds)
                ->when($resultType === 'mid_term' && \Illuminate\Support\Facades\Schema::hasColumn('continuous_assessments', 'counts_for_mid_term'),
                    fn ($q) => $q->where('counts_for_mid_term', true))
                ->groupBy('subject_id')
                ->pluck(DB::raw('SUM(total_marks)'), 'subject_id');
            $examMaxBySubject = DB::table('exams')
                ->where('class_id', $request->class_id)
                ->where('term_id', $request->term_id)
                ->where('academic_year_id', $request->academic_year_id)
                ->whereIn('subject_id', $subjectIds)
                // Real exam papers only: not drafts, cancelled ones or practice quizzes.
                ->tap(fn ($q) => \App\Support\ExamScope::counted($q))
                ->where(fn ($q) => $q->whereNull('type')->orWhereIn('type', ['exam', 'test']))
                ->groupBy('subject_id')
                ->pluck(DB::raw('SUM(total_marks)'), 'subject_id');

            // ── Pre-load ALL exam scores for these students in ONE query ─────
            $allExamScores = collect();
            if ($resultType !== 'mid_term') {
                $fromSubmissions = DB::table('exam_submissions')
                    ->join('exams', 'exam_submissions.exam_id', '=', 'exams.id')
                    ->where('exams.term_id', $request->term_id)
                    ->where('exams.academic_year_id', $request->academic_year_id)
                    ->whereIn('exam_submissions.student_id', $studentIds)
                    ->tap(fn ($q) => \App\Support\ExamScope::counted($q))
                    ->where(fn ($q) => $q->whereNull('exams.type')->orWhereIn('exams.type', ['exam', 'test']))
                    ->whereIn('exams.subject_id', $subjectIds)
                    ->select('exam_submissions.student_id', 'exams.subject_id', 'exams.id as exam_id', 'exam_submissions.score', 'exams.total_marks')
                    ->get();

                $fromLegacy = collect();
                if (\Illuminate\Support\Facades\Schema::hasTable('results')) {
                    $fromLegacy = DB::table('results')
                        ->join('exams', 'results.exam_id', '=', 'exams.id')
                        ->where('exams.term_id', $request->term_id)
                        ->where('exams.academic_year_id', $request->academic_year_id)
                        ->whereIn('results.student_id', $studentIds)
                        ->tap(fn ($q) => \App\Support\ExamScope::counted($q))
                        ->where(fn ($q) => $q->whereNull('exams.type')->orWhereIn('exams.type', ['exam', 'test']))
                        ->whereIn('exams.subject_id', $subjectIds)
                        ->select('results.student_id', 'exams.subject_id', 'exams.id as exam_id', 'results.score', 'exams.total_marks')
                        ->get();
                }

                // A subject can have more than one exam this term (e.g. a CBT paper and a theory paper):
                // they add up to one exam score out of their combined total. Each exam counts once —
                // the legacy results table mirrors exam_submissions.
                $merged = $fromSubmissions->concat($fromLegacy)->unique(fn ($r) => $r->student_id . ':' . $r->exam_id);
                $allExamScores = $merged
                    ->groupBy('student_id')
                    ->map(fn ($rows) => $rows->groupBy('subject_id')->map(fn ($subjectRows) => (object) [
                        'score' => $subjectRows->sum(fn ($r) => (float) $r->score),
                        'total_marks' => null,   // the subject's combined exam total comes from $examMaxBySubject
                    ]));
            }

            // ── Ensure StudentResult rows exist (single upsert) ───────────────
            // total_score/average_score are placeholders here — student_results
            // has no DB default for either (decimal, not nullable), so a brand
            // new row fails this insert outright without them ("Field
            // 'total_score' doesn't have a default value", reproduced live on
            // 2026-09-12 on every "Generate Results" call for a class sitting
            // its first-ever result). The batch update further down (search
            // "Batch update student result summaries") overwrites both with
            // the real computed values a few lines later in this same request.
            $now = now()->toDateTimeString();
            $resultRows = $studentIds->map(fn ($sid) => [
                'student_id'       => $sid,
                'class_id'         => $request->class_id,
                'term_id'          => $request->term_id,
                'academic_year_id' => $request->academic_year_id,
                'result_type'      => $resultType,
                'total_score'      => 0,
                'average_score'    => 0,
                'status'           => 'draft',
                'created_at'       => $now,
                'updated_at'       => $now,
            ])->all();

            DB::table('student_results')->upsert(
                $resultRows,
                ['student_id', 'term_id', 'academic_year_id', 'result_type'],
                ['status', 'updated_at']
            );

            // Fetch all result IDs in one query
            $resultIdMap = StudentResult::where('class_id', $request->class_id)
                ->where('term_id', $request->term_id)
                ->where('academic_year_id', $request->academic_year_id)
                ->where('result_type', $resultType)
                ->whereIn('student_id', $studentIds)
                ->pluck('id', 'student_id');

            // ── Process all student × subject combinations in memory ──────────
            $subjectResultRows  = [];
            $studentSummaryRows = [];
            $generatedResults   = [];
            $hasScoreData       = false;

            $keptSubjects = [];
            $subjectScales = [];
            // Subjects graded without scores: the grade the teacher picked (Mark Sheet).
            $gradeOnlyIds = \Illuminate\Support\Facades\Schema::hasColumn('subjects', 'grade_only')
                ? $subjects->filter(fn ($sub) => ! empty($sub->grade_only))->pluck('id')->all() : [];
            $pickedGrades = $gradeOnlyIds && \Illuminate\Support\Facades\Schema::hasTable('subject_grades')
                ? DB::table('subject_grades')->whereIn('subject_id', $gradeOnlyIds)->where('term_id', $request->term_id)
                    ->whereIn('student_id', $studentIds)->get()->groupBy('student_id')->map(fn ($g) => $g->keyBy('subject_id'))
                : collect();
            foreach ($students as $student) {
                $totalScore   = 0;
                $rawTotal     = 0.0;
                $subjectCount = 0;
                $resultId     = $resultIdMap[$student->id] ?? null;

                if (!$resultId) continue;

                foreach ($subjects as $subject) {
                    if (in_array($subject->id, $gradeOnlyIds, true)) {
                        // Only the grade: not part of the total, average or positions.
                        $pg = $pickedGrades[$student->id][$subject->id] ?? null;
                        if ($pg) {
                            $keptSubjects[$resultId][] = $subject->id;
                            $subjectResultRows[] = [
                                'student_result_id' => $resultId, 'subject_id' => $subject->id,
                                'ca_total' => 0, 'exam_score' => 0, 'total_score' => 0,
                                'grade' => $pg->grade, 'teacher_remark' => $pg->remark ?? $pg->grade,
                                'created_at' => $now, 'updated_at' => $now,
                            ];
                        }
                        continue;
                    }
                    $caRow     = $allCaTotals[$student->id][$subject->id] ?? null;
                    $examRow   = $allExamScores[$student->id][$subject->id] ?? null;
                    $caTotal   = (float) ($caRow->ca_total ?? 0);
                    $examScore = (float) ($examRow->score ?? 0);
                    if ($caTotal > 0 || $examScore > 0) {
                        $hasScoreData = true;
                    }
                    if ($useWeightedBlend) {
                        $caMax   = (float) ($caMaxBySubject[$subject->id] ?? 0);
                        $examMax = (float) ($examMaxBySubject[$subject->id] ?? $examRow->total_marks ?? 0);
                        $caPct   = $caMax > 0 ? min(100, $caTotal / $caMax * 100) : null;
                        // An exam set for the subject but not taken counts as 0; no exam at all is left out.
                        $examPct = ($examRow || isset($examMaxBySubject[$subject->id]))
                            ? ($examMax > 0 ? min(100, $examScore / $examMax * 100) : $examScore)
                            : null;
                        // The half-term report is the half-term CA(s) only: exams set for the term don't count.
                        if ($resultType === 'mid_term') {
                            $examPct = null;
                        }
                        // Nothing set for this subject this term: it is not on the result at all
                        // (it used to print as 0 with a grade, or as NA for duplicates).
                        if ($caPct === null && $examPct === null) {
                            continue;
                        }
                        // Nothing entered for this child in this subject: not on their result (it showed a
                        // total and an F9 although the teacher had entered no score).
                        if (! $caRow && ! $examRow) {
                            continue;
                        }
                        // Marks on the set-up's scale (1st CA 20 + 2nd CA 20 + Exam 60 = 100): the total is the
                        // marks scored, with anything not yet entered counting 0 — a CBT of 16/20 with the theory
                        // paper still to come is 16, not 80%. A part set out of more than its weight (an exam
                        // out of 100 on a 60 weight) is scaled down to that weight.
                        $examMaxSet = (float) ($examMaxBySubject[$subject->id] ?? 0);
                        $onScale = $resultType !== 'mid_term' && $caWeight > 0 && $examWeight > 0 && abs(($caWeight + $examWeight) - 100) < 0.01;
                        $caPart = $caMax > $caWeight + 0.01 ? $caTotal / $caMax * $caWeight : $caTotal;
                        $examPart = $examMaxSet > $examWeight + 0.01 ? $examScore / $examMaxSet * $examWeight : $examScore;
                        if ($onScale) {
                            $examScore = round($examPart, 2);
                            $subjectTotal = round(min(100, $caPart + $examPart), 2);
                        } elseif ($caPct === null && $examPct === null) {
                            $subjectTotal = 0.0;
                        } elseif ($caPct === null || $caWeight <= 0) {
                            $subjectTotal = round($examPct ?? 0, 2);
                        } elseif ($examPct === null || $examWeight <= 0) {
                            $subjectTotal = round($caPct, 2);
                        } else {
                            $subjectTotal = round(($caPct * $caWeight + $examPct * $examWeight) / ($caWeight + $examWeight), 2);
                        }
                    } else {
                        $subjectTotal = round($caTotal + $examScore, 2);
                    }

                    $totalScore += $subjectTotal;
                    $rawTotal += $caTotal;
                    $subjectCount++;
                    $keptSubjects[$resultId][] = $subject->id;

                    // A special subject can have its own grading scale.
                    $subjectScale = ! empty($subject->grading_system_id ?? null)
                        ? ($subjectScales[$subject->grading_system_id] ??= GradingSystem::find($subject->grading_system_id))
                        : null;
                    $gradeInfo = $subjectScale
                        ? $this->gradeSubjectScore($subjectTotal, null, $subjectScale)
                        : $this->gradeSubjectScore($subjectTotal, $resultConfig, $gradingSystem);

                    $subjectResultRows[] = [
                        'student_result_id' => $resultId,
                        'subject_id'        => $subject->id,
                        'ca_total'          => $caTotal,
                        'exam_score'        => $examScore,
                        'total_score'       => $subjectTotal,
                        'grade'             => $gradeInfo['grade'],
                        'teacher_remark'    => $gradeInfo['teacher_remark'],
                        'created_at'        => $now,
                        'updated_at'        => $now,
                    ];
                }

                $averageScore = $subjectCount > 0 ? $totalScore / $subjectCount : 0;
                $overallGrade = $this->gradeSubjectScore($averageScore, $resultConfig, $gradingSystem);

                $studentSummaryRows[] = [
                    'id'            => $resultId,
                    // Half-term: the marks actually scored (e.g. 168 of 14 × 20), not a sum of percentages.
                    'total_score'   => ($resultType === 'mid_term' && $useWeightedBlend) ? round($rawTotal, 2) : $totalScore,
                    'average_score' => $averageScore,
                    'grade'         => $overallGrade['grade'],
                    'updated_at'    => $now,
                ];

                $generatedResults[] = [
                    'student_id'   => $student->id,
                    'student_name' => $student->name ?? 'N/A',
                    'total_score'  => $totalScore,
                    'average'      => round($averageScore, 2),
                    'grade'        => $overallGrade['grade'],
                ];
            }

            // ── Batch upsert subject results (1 query) ────────────────────────
            if (!empty($subjectResultRows)) {
                DB::table('subject_results')->upsert(
                    $subjectResultRows,
                    ['student_result_id', 'subject_id'],
                    ['ca_total', 'exam_score', 'total_score', 'grade', 'teacher_remark', 'updated_at']
                );
            }

            foreach ($resultIdMap as $rid) {
                DB::table('subject_results')->where('student_result_id', $rid)
                    ->whereNotIn('subject_id', $keptSubjects[$rid] ?? [0])->delete();
            }

            // ── Subject statistics: single aggregate query, keyed by subject_id
            $statsMap = DB::table('subject_results')
                ->whereIn('student_result_id', $resultIdMap->values())
                ->select(
                    'subject_id',
                    DB::raw('MAX(total_score) as highest'),
                    DB::raw('MIN(total_score) as lowest'),
                    DB::raw('AVG(total_score) as average')
                )
                ->groupBy('subject_id')
                ->get()
                ->keyBy('subject_id');

            // Update subject results with stats (batch UPDATE per subject)
            foreach ($subjects as $subject) {
                $stats = $statsMap[$subject->id] ?? null;
                if (!$stats) continue;
                DB::table('subject_results')
                    ->whereIn('student_result_id', $resultIdMap->values())
                    ->where('subject_id', $subject->id)
                    ->update([
                        'highest_score' => $stats->highest,
                        'lowest_score'  => $stats->lowest,
                        'class_average' => $stats->average,
                        'updated_at'    => $now,
                    ]);
            }

            // ── Batch update student result summaries ─────────────────────────
            foreach ($studentSummaryRows as $row) {
                DB::table('student_results')->where('id', $row['id'])->update([
                    'total_score'   => $row['total_score'],
                    'average_score' => $row['average_score'],
                    'grade'         => $row['grade'],
                    'updated_at'    => $row['updated_at'],
                ]);
            }

            // Always: this also sets "out of" and the class average (they went stale while
            // position was switched off). Whether position prints is up to the report settings.
            $this->calculatePositions(
                $request->class_id,
                $request->term_id,
                $request->academic_year_id,
                $resultType
            );

            DB::commit();
            \App\Support\ResultFreshness::markGenerated((int) $request->class_id, (int) $request->term_id, (int) $request->academic_year_id, $resultType);
            \App\Support\AuditLog::record('results', (int) $request->class_id, 'generated',
                'Generated ' . ($resultType === 'mid_term' ? 'half-term' : 'end-of-term') . ' results — ' . ($classRow->name ?? 'a class'));

            return response()->json([
                'message' => 'Results generated successfully',
                'warning' => ! $hasScoreData
                    ? 'No CA or exam scores were found for this class and term. Results were created with zero scores — upload scores first, then regenerate.'
                    : null,
                'summary' => [
                    'total_students' => count($generatedResults),
                    'class_id' => $request->class_id,
                    'term_id' => $request->term_id,
                    'result_type' => $resultType,
                    'section_type' => $sectionType,
                    'result_configuration_id' => $resultConfig?->id,
                    'scoring_mode' => $useWeightedBlend ? 'weighted' : 'legacy_additive',
                    'ca_weight' => $caWeight,
                    'exam_weight' => $examWeight,
                ],
                'results' => $generatedResults
            ]);
        } catch (\Exception $e) {
            report($e);
            DB::rollBack();
            return response()->json([
                'error' => 'Failed to generate results',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get student result
     */
    public function getStudentResult(Request $request, $studentId, $termId, $academicYearId): JsonResponse
    {
        try {
            // ── Row-level scoping ────────────────────────────────────────────
            $user  = Auth::user();
            $ownId = $this->ownStudentId($user);
            if ($ownId !== null && (int) $ownId !== (int) $studentId) {
                return $this->forbiddenResponse('You may only view your own results.');
            }

            $guardianStudentIds = null;
            if ($ownId === null) {
                $guardianStudentIds = $this->accessibleStudentIdsForGuardian($user);
                if ($guardianStudentIds !== null) {
                    if (! in_array((int) $studentId, $guardianStudentIds, true)) {
                        return $this->forbiddenResponse('This student is not one of your children.');
                    }
                } else {
                    $classIds = $this->accessibleClassIds($user);
                    if ($classIds !== null) {
                        $studentClassId = Student::where('id', $studentId)->value('class_id');
                        if (! in_array($studentClassId, $classIds, true)) {
                            return $this->forbiddenResponse('This student is not in one of your assigned classes.');
                        }
                    }
                }
            }

            $resultType = $request->query('result_type', 'end_term');

            // Draft results follow the current scores and Result Settings.
            $classOfResult = StudentResult::where('student_id', $studentId)->where('term_id', $termId)
                ->where('academic_year_id', $academicYearId)->where('result_type', $resultType)->value('class_id');
            if ($classOfResult) {
                \App\Support\ResultFreshness::ensure((int) $classOfResult, (int) $termId, (int) $academicYearId, (string) $resultType);
            }

            $result = StudentResult::where('student_id', $studentId)
                ->where('term_id', $termId)
                ->where('academic_year_id', $academicYearId)
                ->where('result_type', $resultType)
                ->with(['subjectResults.subject', 'student:id,school_id,class_id,arm_id'])
                ->first();

            if (!$result) {
                return response()->json([
                    'error' => 'Result not found',
                    'message' => 'No result generated for this student and term'
                ], 404);
            }

            $isStudentOrGuardian = $ownId !== null || $guardianStudentIds !== null;
            if ($isStudentOrGuardian && $result->status !== 'published') {
                return response()->json([
                    'error' => 'Result not found',
                    'message' => 'Results for this term have not been published yet.',
                ], 404);
            }

            $psychomotor = $result->psychomotorAssessment();
            $config      = ResultReportBuilder::resolveConfigForClass(
                (int) $result->class_id,
                (int) (School::first()?->id ?? 0)
            );

            $payload = ResultReportBuilder::buildStudentPayload($result, $psychomotor, $config);

            if ($isStudentOrGuardian) {
                return response()->json(['data' => $payload]);
            }

            // Lets the dashboard's comment dialog only render the field(s)
            // this particular staff member is allowed to save, instead of
            // showing both and having one silently fail on submit.
            $payload['can_edit_class_teacher_comment'] = $this->assertCanEditClassTeacherComment($user, $result) === null;
            $payload['can_edit_principal_comment'] = $this->assertCanEditPrincipalComment($user) === null;

            return response()->json([
                'result' => $result,
                'psychomotor_assessment' => $psychomotor,
                'data' => $payload,
            ]);
        } catch (\Exception $e) {
            report($e);
            return response()->json([
                'error' => 'Failed to fetch result',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get class results
     */
    public function getClassResults(Request $request, $classId): JsonResponse
    {
        try {
            // ── Row-level scoping ────────────────────────────────────────────
            $user     = Auth::user();
            $classIds = $this->accessibleClassIds($user);
            if ($classIds !== null && !in_array((int) $classId, $classIds, true)) {
                return $this->forbiddenResponse('You are not assigned to this class.');
            }

        $validator = Validator::make($request->all(), [
                'term_id' => 'required|exists:terms,id',
            'academic_year_id' => 'required|exists:academic_years,id',
            'result_type' => 'nullable|in:mid_term,end_term',
        ]);

        if ($validator->fails()) {
            return response()->json([
                    'error' => 'Validation failed',
                    'messages' => $validator->errors()
            ], 422);
        }

            $resultType = $request->input('result_type', 'end_term');
            \App\Support\ResultFreshness::ensure((int) $classId, (int) $request->term_id, (int) $request->academic_year_id, (string) $resultType);

            $armId = (int) $request->input('arm_id');   // one arm of the class
            $results = StudentResult::where('class_id', $classId)
                ->whereHas('student', fn ($q) => $q->when($armId > 0, fn ($w) => $w->where('arm_id', $armId)))
                ->where('term_id', $request->term_id)
                ->where('academic_year_id', $request->academic_year_id)
                ->where('result_type', $resultType)
                ->with(['student.user', 'subjectResults.subject'])
                ->orderBy('position')
                ->get();

            $statistics = [
                'total_students' => $results->count(),
                'class_average' => $results->avg('average_score') ?? 0,
                'highest_average' => $results->max('average_score') ?? 0,
                'lowest_average' => $results->min('average_score') ?? 0,
            ];

            return response()->json([
                    'results' => $results,
                'statistics' => $statistics
            ]);
        } catch (\Exception $e) {
            report($e);
            return response()->json([
                'error' => 'Failed to fetch class results',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Add comments to result
     */
    public function addComments(Request $request, $resultId): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'result.manage')) {
            return $denied;
        }

        $result = StudentResult::with('student')->find($resultId);

        if (!$result) {
            return response()->json(['error' => 'Result not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'class_teacher_comment' => 'nullable|string|max:500',
            'teacher_comment' => 'nullable|string|max:500',
            'principal_comment' => 'nullable|string|max:500',
            'next_term_begins' => 'nullable|date',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors()
            ], 422);
        }

        $user = $request->user() ?: auth()->user();

        // result.manage alone doesn't distinguish "any staff who can generate
        // results" from "this student's actual class teacher" / "a principal"
        // — every teacher-tier role has result.manage by default (see
        // RoleCapabilityService::DEFAULTS), so without this a subject teacher
        // with no relationship to this class could write the class teacher's
        // remark, or any teacher could write the principal's.
        if (($request->filled('class_teacher_comment') || $request->filled('teacher_comment'))
            && ($denied = $this->assertCanEditClassTeacherComment($user, $result))) {
            return $denied;
        }

        if ($request->filled('principal_comment')
            && ($denied = $this->assertCanEditPrincipalComment($user))) {
            return $denied;
        }

        try {
            $payload = $request->only([
                'class_teacher_comment',
                'principal_comment',
                'next_term_begins',
            ]);

            if ($request->filled('teacher_comment') && ! $request->filled('class_teacher_comment')) {
                $payload['class_teacher_comment'] = $request->teacher_comment;
            }

            if (empty($payload['next_term_begins'])) {
                $resolved = ResultReportBuilder::resolveNextTermBegins($result);
                if ($resolved) {
                    $payload['next_term_begins'] = $resolved;
                }
            }

            $result->update($payload);

            return response()->json([
                'message' => 'Comments added successfully',
                'result' => $result->fresh()
            ]);
        } catch (\Exception $e) {
            report($e);
            return response()->json([
                'error' => 'Failed to add comments',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Approve result
     */
    public function approveResult(Request $request, $resultId): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'result.manage')) {
            return $denied;
        }

        $result = StudentResult::find($resultId);

        if (!$result) {
            return response()->json(['error' => 'Result not found'], 404);
        }

        try {
            $user = Auth::user();

            $result->update([
                'status' => 'approved',
                'approved_at' => now(),
                'approved_by' => $user->id,
            ]);

            return response()->json([
                'message' => 'Result approved successfully',
                'result' => $result->fresh()
            ]);
        } catch (\Exception $e) {
            report($e);
            return response()->json([
                'error' => 'Failed to approve result',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Publish results (make available to students/parents)
     */
    public function publishResults(Request $request): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'result.manage')) {
            return $denied;
        }

        $validator = Validator::make($request->all(), [
            'class_id' => 'required|exists:classes,id',
            'term_id' => 'required|exists:terms,id',
            'academic_year_id' => 'required|exists:academic_years,id',
            'result_type' => 'nullable|in:mid_term,end_term',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors()
            ], 422);
        }

        try {
            DB::beginTransaction();

            $resultType = $request->input('result_type', 'end_term');

            $user = Auth::user();
            $adminRoles = ['school_admin', 'principal', 'vice_principal', 'admin'];
            $canPublishDraft = in_array($user?->role, $adminRoles, true);
            $publishableStatuses = $canPublishDraft ? ['approved', 'draft'] : ['approved'];

            $updated = StudentResult::where('class_id', $request->class_id)
                ->where('term_id', $request->term_id)
                ->where('academic_year_id', $request->academic_year_id)
                ->where('result_type', $resultType)
                ->whereIn('status', $publishableStatuses)
                ->update([
                    'status' => 'published',
                    'approved_at' => now(),
                    'approved_by' => Auth::id(),
                ]);

            DB::commit();
            if ($updated > 0) {
                \App\Support\AuditLog::record('results', (int) $request->class_id, 'published',
                    'Published ' . ($resultType === 'mid_term' ? 'half-term' : 'end-of-term') . " results to parents ({$updated}) — " . (DB::table('classes')->where('id', $request->class_id)->value('name') ?? 'a class'));
            }

            return response()->json([
                'message' => 'Results published successfully',
                'published_count' => $updated
            ]);
        } catch (\Exception $e) {
            report($e);
            DB::rollBack();
            return response()->json([
                'error' => 'Failed to publish results',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get all results for a student across terms.
     */
    public function getStudentResults(Request $request, int $studentId): JsonResponse
    {
        // ── Row-level scoping (was previously unscoped — any authenticated
        // tenant user could view any other student's full result history by
        // guessing an ID) ──────────────────────────────────────────────────
        $user  = Auth::user();
        $ownId = $this->ownStudentId($user);
        if ($ownId !== null && (int) $ownId !== $studentId) {
            return $this->forbiddenResponse('You may only view your own results.');
        }

        if ($ownId === null) {
            $guardianStudentIds = $this->accessibleStudentIdsForGuardian($user);
            if ($guardianStudentIds !== null) {
                if (!in_array($studentId, $guardianStudentIds, true)) {
                    return $this->forbiddenResponse('This student is not one of your children.');
                }
            } else {
                $classIds = $this->accessibleClassIds($user);
                if ($classIds !== null) {
                    $studentClassId = Student::where('id', $studentId)->value('class_id');
                    if (!in_array($studentClassId, $classIds, true)) {
                        return $this->forbiddenResponse('This student is not in one of your assigned classes.');
                    }
                }
            }
        }

        $results = StudentResult::with(['subjectResults.subject', 'term', 'academicYear'])
            ->where('student_id', $studentId)
            ->orderByDesc('created_at')
            ->get();

        return response()->json(['results' => $results]);
    }

    /**
     * Unpublish results (revert published → approved).
     */
    public function unpublishResults(Request $request): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'result.manage')) {
            return $denied;
        }

        $validator = Validator::make($request->all(), [
            'class_id'         => 'required|exists:classes,id',
            'term_id'          => 'required|exists:terms,id',
            'academic_year_id' => 'required|exists:academic_years,id',
            'result_type'      => 'nullable|in:mid_term,end_term',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'messages' => $validator->errors()], 422);
        }

        $resultType = $request->input('result_type', 'end_term');

        $updated = StudentResult::where('class_id', $request->class_id)
            ->where('term_id', $request->term_id)
            ->where('academic_year_id', $request->academic_year_id)
            ->where('result_type', $resultType)
            ->where('status', 'published')
            ->update(['status' => 'approved']);

        return response()->json(['message' => $updated ? "{$updated} result(s) recalled — students and parents can no longer see them until you publish again." : 'No published results to recall for this class and term.', 'updated_count' => $updated]);
    }

    /**
     * Generate mid-term results (delegates to generateResults with type hint).
     */
    public function generateMidTermResults(Request $request): JsonResponse
    {
        $request->merge(['result_type' => 'mid_term']);
        return $this->generateResults($request);
    }

    /**
     * Generate end-of-term results (delegates to generateResults with type hint).
     */
    public function generateEndOfTermResults(Request $request): JsonResponse
    {
        $request->merge(['result_type' => 'end_term']);
        return $this->generateResults($request);
    }

    /**
     * Generate annual/cumulative results across terms.
     */
    public function generateAnnualResults(Request $request): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'result.manage')) {
            return $denied;
        }

        $validator = Validator::make($request->all(), [
            'class_id'         => 'required|exists:classes,id',
            'academic_year_id' => 'required|exists:academic_years,id',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'messages' => $validator->errors()], 422);
        }

        try {
            $termResults = StudentResult::with('subjectResults')
                ->where('class_id', $request->class_id)
                ->where('academic_year_id', $request->academic_year_id)
                ->where('status', 'published')
                ->get()
                ->groupBy('student_id');

            $annual = [];
            foreach ($termResults as $studentId => $results) {
                $avgScore = round($results->avg('average_score'), 2);
                $annual[] = [
                    'student_id'    => $studentId,
                    'class_id'      => $request->class_id,
                    'academic_year_id' => $request->academic_year_id,
                    'terms_count'   => $results->count(),
                    'annual_average'=> $avgScore,
                    'grade'         => $results->first()?->grade,
                ];
            }

            return response()->json([
                'message' => 'Annual results calculated',
                'results' => $annual,
                'total'   => count($annual),
            ]);

        } catch (\Exception $e) {
            report($e);
            return response()->json(['error' => 'Failed to generate annual results', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Helper: Calculate class positions using a single UPDATE + RANK() window function.
     * Replaces N individual UPDATE queries (one per student) with one statement.
     */
    private function calculatePositions($classId, $termId, $academicYearId, string $resultType = 'end_term'): void
    {
        // Aggregate stats in one query — avg() returns null when no rows match
        $stats = DB::table('student_results')
            ->where('class_id', $classId)
            ->where('term_id', $termId)
            ->where('academic_year_id', $academicYearId)
            ->where('result_type', $resultType)
            ->selectRaw('COUNT(*) as total, COALESCE(AVG(average_score), 0) as avg_score')
            ->first();

        $totalStudents = (int) ($stats->total ?? 0);
        $classAverage  = round((float) ($stats->avg_score ?? 0), 2);

        if ($totalStudents === 0) {
            $this->calculateSubjectPositions($classId, $termId, $academicYearId, $resultType);
            return;
        }

        // Single statement: RANK() inside a derived table joined back to the live table.
        // RANK() assigns ties the same rank and skips the next (dense behaviour not needed here).
        DB::statement('
            UPDATE student_results sr
            JOIN (
                SELECT id,
                       RANK() OVER (ORDER BY average_score DESC) AS rk
                FROM student_results
                WHERE class_id        = ?
                  AND term_id         = ?
                  AND academic_year_id = ?
                  AND result_type     = ?
            ) ranked ON sr.id = ranked.id
            SET sr.position      = ranked.rk,
                sr.out_of        = ?,
                sr.class_average = ?
        ', [$classId, $termId, $academicYearId, $resultType, $totalStudents, $classAverage]);

        $this->calculateSubjectPositions($classId, $termId, $academicYearId, $resultType);
    }

    /**
     * Helper: Calculate per-subject positions using RANK() OVER (PARTITION BY subject_id).
     * Replaces (subjects × students) individual UPDATE queries with one statement.
     */
    private function calculateSubjectPositions($classId, $termId, $academicYearId, string $resultType = 'end_term'): void
    {
        // One UPDATE: partition by subject so each subject gets its own 1-based ranking.
        DB::statement('
            UPDATE subject_results sr
            JOIN student_results   stu ON sr.student_result_id = stu.id
            JOIN (
                SELECT sr2.id,
                       RANK() OVER (
                           PARTITION BY sr2.subject_id
                           ORDER BY sr2.total_score DESC
                       ) AS rk
                FROM subject_results sr2
                JOIN student_results stu2 ON sr2.student_result_id = stu2.id
                WHERE stu2.class_id         = ?
                  AND stu2.term_id          = ?
                  AND stu2.academic_year_id = ?
                  AND stu2.result_type      = ?
            ) ranked ON sr.id = ranked.id
            SET sr.position = ranked.rk
            WHERE stu.class_id         = ?
              AND stu.term_id          = ?
              AND stu.academic_year_id = ?
              AND stu.result_type      = ?
        ', [$classId, $termId, $academicYearId, $resultType, $classId, $termId, $academicYearId, $resultType]);
    }

    private function resolveResultType(Request $request): string
    {
        $type = $request->input('result_type', 'end_term');

        return in_array($type, ['mid_term', 'end_term'], true) ? $type : 'end_term';
    }

    /** Admin-tier roles that may write either comment field on any result. */
    private const RESULT_COMMENT_ADMIN_ROLES = ['super_admin', 'school_admin', 'principal', 'vice_principal', 'admin'];

    /**
     * Only this result's own class teacher (arm-level takes priority over the
     * class-wide one, same precedence as resolveClassTeacherId() elsewhere)
     * or an admin-tier role may write the class teacher's remark.
     */
    private function assertCanEditClassTeacherComment($user, StudentResult $result): ?JsonResponse
    {
        if (! $user) {
            return $this->forbiddenResponse('You do not have permission for this action.');
        }

        if (in_array($user->role, self::RESULT_COMMENT_ADMIN_ROLES, true)) {
            return null;
        }

        $teacher = $user->teacher;
        if ($teacher && $this->resolveClassTeacherId($result->student) === (int) $teacher->id) {
            return null;
        }

        return $this->forbiddenResponse("You are not this student's class teacher.");
    }

    /** Only the principal, vice principal, or a school/sub-admin may write the principal's remark. */
    private function assertCanEditPrincipalComment($user): ?JsonResponse
    {
        if ($user && in_array($user->role, self::RESULT_COMMENT_ADMIN_ROLES, true)) {
            return null;
        }

        return $this->forbiddenResponse('Only the principal, vice principal, or a school admin may set the principal comment.');
    }

    /**
     * Grade a numeric score using the section's ResultConfiguration (if any) and GradingSystem.
     *
     * @return array{grade: string, teacher_remark: string}
     */
    private function gradeSubjectScore(float $score, ?ResultConfiguration $config, ?GradingSystem $gradingSystem): array
    {
        if ($config && $config->grade_style === 'remarks_only' && ! empty($config->remark_bands)) {
            foreach ($config->remark_bands as $band) {
                $min = (float) ($band['min'] ?? 0);
                $max = (float) ($band['max'] ?? 100);
                if ($score >= $min && $score <= $max) {
                    $text = (string) ($band['remark'] ?? '—');

                    return ['grade' => $text, 'teacher_remark' => $text];
                }
            }

            return ['grade' => '—', 'teacher_remark' => ''];
        }

        if ($config && $config->grade_style === 'percentage') {
            $pct = (string) round($score, 2) . '%';

            return ['grade' => $pct, 'teacher_remark' => ''];
        }

        if (! $gradingSystem) {
            return ['grade' => 'N/A', 'teacher_remark' => ''];
        }

        $g = $gradingSystem->getGrade($score);

        return [
            'grade' => $g['grade'],
            'teacher_remark' => $g['remark'] ?? $this->remarkForLetterGrade($g['grade']),
        ];
    }

    /**
     * Fallback remarks when the grading system does not supply a remark string.
     */
    private function remarkForLetterGrade(string $grade): string
    {
        $remarks = [
            'A' => 'Excellent performance',
            'B' => 'Very good performance',
            'C' => 'Good performance',
            'D' => 'Fair performance',
            'E' => 'Pass',
            'F' => 'Needs improvement',
        ];

        return $remarks[$grade] ?? 'N/A';
    }
}
