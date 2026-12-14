<?php

namespace App\Http\Controllers;

use App\Models\ContinuousAssessment;
use App\Models\Exam;
use App\Models\School;
use App\Models\Student;
use App\Models\Subject;
use App\Support\ExamScoreSync;
use App\Support\ResultReportBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Mark sheet: one grid per class + subject + term where a teacher types every
 * student's CA and exam scores (or uploads them as CSV). Columns are the
 * subject's CAs for the term and its exam; when none exist yet they are
 * proposed from the class's result settings (e.g. 1st CA /10, 2nd CA /10 …
 * Exam /60) and created on first save. Scores land in the same tables result
 * generation reads (ca_scores, exam_submissions).
 */
class MarkSheetController extends Controller
{
    private function context(Request $request): array|JsonResponse
    {
        $data = $request->validate([
            'class_id' => 'required|integer|exists:classes,id',
            'subject_id' => 'required|integer|exists:subjects,id',
            'term_id' => 'required|integer|exists:terms,id',
            'academic_year_id' => 'nullable|integer|exists:academic_years,id',
        ]);
        $data['academic_year_id'] = $data['academic_year_id']
            ?? DB::table('terms')->where('id', $data['term_id'])->value('academic_year_id')
            ?? DB::table('academic_years')->where('is_current', true)->value('id');
        if (! $data['academic_year_id']) {
            return response()->json(['message' => 'Choose an academic year.'], 422);
        }
        if ($denied = $this->requireCapability($request, 'cbt.manage')) {
            return $denied;
        }
        if ($denied = $this->assertCanManageSubjectResource($request->user(), (int) $data['subject_id'], (int) $data['class_id'], 'mark sheet')) {
            return $denied;
        }
        // A teacher given the subject for one arm only sees and scores that arm.
        $data['arm_limit'] = $this->subjectArmLimit($request->user(), (int) $data['subject_id'], (int) $data['class_id']);

        return $data;
    }

    /** Columns for this sheet: existing CAs + exam, else proposals from the result settings. */
    private function columns(array $ctx): array
    {
        $school = School::first();
        $config = ResultReportBuilder::resolveConfigForClass((int) $ctx['class_id'], (int) ($school?->id ?? 0));
        $caWeight = $config ? (float) $config->ca_weight : 40.0;
        $examWeight = $config ? (float) $config->exam_weight : 60.0;

        $cols = [];
        $cas = ContinuousAssessment::where('class_id', $ctx['class_id'])->where('subject_id', $ctx['subject_id'])
            ->where('term_id', $ctx['term_id'])->orderBy('assessment_date')->orderBy('id')->get();
        foreach ($cas as $ca) {
            $cols[] = ['key' => "ca:{$ca->id}", 'kind' => 'ca', 'label' => $ca->name, 'max' => (float) $ca->total_marks, 'exists' => true,
                'mid_term' => (bool) ($ca->counts_for_mid_term ?? true)];
        }
        if ($cas->isEmpty() && $caWeight > 0) {
            $components = is_array($config?->assessment_components) ? $config->assessment_components : [];
            if (! $components) {
                $components = [['name' => '1st CA', 'max' => $caWeight / 2], ['name' => '2nd CA', 'max' => $caWeight / 2]];
            }
            foreach (array_values($components) as $i => $c) {
                $cols[] = ['key' => "new-ca:{$i}", 'kind' => 'ca', 'label' => (string) ($c['name'] ?? 'CA ' . ($i + 1)),
                    // Mid-term reports use the 1st CA by default (tick others on the sheet if wanted).
                    'max' => (float) ($c['max'] ?? $c['weight'] ?? 10), 'exists' => false, 'mid_term' => $i === 0];
            }
        }

        // Every exam paper for the subject this term (a CBT paper and a theory paper add up to the exam score).
        $exams = Exam::where('class_id', $ctx['class_id'])->where('subject_id', $ctx['subject_id'])
            ->where('term_id', $ctx['term_id'])->where('academic_year_id', $ctx['academic_year_id'])
            ->tap(fn ($q) => \App\Support\ExamScope::counted($q))
            ->where(fn ($q) => $q->whereNull('type')->orWhereIn('type', ['exam', 'test']))
            ->orderByDesc('is_cbt')->orderBy('id')->get();
        foreach ($exams as $exam) {
            $cols[] = ['key' => "exam:{$exam->id}", 'kind' => 'exam', 'label' => $exam->is_cbt ? "{$exam->name} (CBT)" : $exam->name,
                'max' => (float) $exam->total_marks, 'exists' => true, 'mid_term' => false, 'cbt' => (bool) $exam->is_cbt];
        }
        $hasTheory = $exams->contains(fn ($e) => ! $e->is_cbt);
        if (! $hasTheory && $examWeight > 0) {
            // Only a CBT paper (or nothing yet): offer the theory paper; with a CBT its marks are what's left of the exam.
            $cbtMax = (float) $exams->sum('total_marks');
            $cols[] = ['key' => 'new-exam', 'kind' => 'exam', 'label' => $exams->isEmpty() ? 'Exam' : 'Theory',
                'max' => $cbtMax > 0 ? max($examWeight - $cbtMax, 10) : $examWeight, 'exists' => false, 'mid_term' => false, 'cbt' => false];
        }

        return ['columns' => $cols, 'ca_weight' => $caWeight, 'exam_weight' => $examWeight];
    }

    /** GET /assessments/marksheet?class_id&subject_id&term_id[&academic_year_id] */
    public function show(Request $request): JsonResponse
    {
        $ctx = $this->context($request);
        if ($ctx instanceof JsonResponse) {
            return $ctx;
        }
        if (self::isGradeOnly((int) $ctx['subject_id'])) {
            return $this->showGrades($request, $ctx);
        }
        $layout = $this->columns($ctx);

        $students = Student::where('class_id', $ctx['class_id'])
            // Optional section (arm), like "JSS ONE · DIAMOND".
            ->when($request->filled('arm_id'), fn ($q) => $q->where('arm_id', (int) $request->arm_id))
            ->when($ctx['arm_limit'] ?? null, fn ($q, $arms) => $q->whereIn('arm_id', $arms))
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))
            ->orderBy('first_name')->orderBy('last_name')->get(['id', 'first_name', 'last_name', 'admission_number']);
        $ids = $students->pluck('id');

        $caIds = collect($layout['columns'])->where('kind', 'ca')->where('exists', true)->map(fn ($c) => (int) substr($c['key'], 3));
        $caScores = DB::table('ca_scores')->whereIn('continuous_assessment_id', $caIds)->whereIn('student_id', $ids)
            ->get(['continuous_assessment_id', 'student_id', 'score'])->groupBy('student_id');
        $examIds = collect($layout['columns'])->filter(fn ($c) => $c['kind'] === 'exam' && $c['exists'])->map(fn ($c) => (int) substr($c['key'], 5))->values();
        $examScores = DB::table('exam_submissions')->whereIn('exam_id', $examIds)->whereIn('student_id', $ids)
            ->get(['exam_id', 'student_id', 'score'])->groupBy('student_id');

        $rows = $students->map(function ($s) use ($caScores, $examScores) {
            $values = [];
            foreach ($caScores[$s->id] ?? [] as $r) {
                $values["ca:{$r->continuous_assessment_id}"] = (float) $r->score;
            }
            foreach ($examScores[$s->id] ?? [] as $r) {
                if ($r->score !== null) {
                    $values["exam:{$r->exam_id}"] = (float) $r->score;
                }
            }

            return ['student_id' => $s->id, 'name' => trim("{$s->first_name} {$s->last_name}"), 'admission_number' => $s->admission_number, 'values' => (object) $values];
        });

        return response()->json($layout + ['academic_year_id' => (int) $ctx['academic_year_id'], 'rows' => $rows,
            'can_edit_columns' => self::canEditColumns($request->user()),
            // The arms this teacher scores (null = all): "Your arm: GOLD".
            'my_arms' => ($ctx['arm_limit'] ?? null) ? DB::table('arms')->whereIn('id', $ctx['arm_limit'])->pluck('name')->all() : null]);
    }

    /** POST /assessments/marksheet {class_id, subject_id, term_id, academic_year_id?, columns?, rows: [{student_id, values: {key: score|null}}]} */
    public function save(Request $request): JsonResponse
    {
        $ctx = $this->context($request);
        if ($ctx instanceof JsonResponse) {
            return $ctx;
        }
        if (self::isGradeOnly((int) $ctx['subject_id'])) {
            return $this->saveGrades($request, $ctx);
        }
        $request->validate([
            'rows' => 'required|array',
            'rows.*.student_id' => 'required|integer',
            'rows.*.values' => 'nullable|array',
            'columns' => 'nullable|array',
            'columns.*.key' => 'required|string',
            'columns.*.label' => 'nullable|string|max:100',
            'columns.*.max' => 'nullable|numeric|min:1|max:1000',
            'columns.*.mid_term' => 'nullable|boolean',
        ]);

        $layout = $this->columns($ctx);
        // The CA / exam columns and their marks come from Result Settings and bind every class:
        // only school leadership changes them here. Teachers enter scores.
        $edits = self::canEditColumns($request->user())
            ? collect($request->input('columns', []))->keyBy('key')
            : collect();
        // Columns the teacher added on the sheet (e.g. "Mid-term test") become new CAs.
        foreach ($edits as $key => $e) {
            if (str_starts_with((string) $key, 'add:')) {
                $layout['columns'][] = ['key' => $key, 'kind' => 'ca', 'label' => trim((string) ($e['label'] ?? '')) ?: 'CA',
                    'max' => (float) ($e['max'] ?? 10), 'exists' => false, 'mid_term' => (bool) ($e['mid_term'] ?? false)];
            }
        }
        $classStudents = Student::where('class_id', $ctx['class_id'])->when($ctx['arm_limit'] ?? null, fn ($q, $arms) => $q->whereIn('arm_id', $arms))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $teacherId = DB::table('teachers')->where('user_id', $request->user()->id)->value('id');
        $schoolId = School::first()?->id;
        // exams.created_by references teachers.id (not users.id). When an admin
        // saves the sheet, credit the subject's teacher, else any teacher.
        $examCreatorId = $teacherId
            ?: DB::table('subjects')->where('id', $ctx['subject_id'])->value('teacher_id')
            ?: DB::table('teachers')->orderBy('id')->value('id');
        if ($examCreatorId && ! DB::table('teachers')->where('id', $examCreatorId)->exists()) {
            $examCreatorId = DB::table('teachers')->orderBy('id')->value('id');
        }
        $needsExam = collect($layout['columns'])->contains(fn ($c) => ! $c['exists'] && $c['kind'] !== 'ca');
        if ($needsExam && ! $examCreatorId) {
            return response()->json(['message' => 'Add at least one teacher before recording exam scores.'], 422);
        }

        // Validate every score against its column's maximum before writing anything.
        $maxByKey = [];
        foreach ($layout['columns'] as $c) {
            $maxByKey[$c['key']] = (float) ($edits[$c['key']]['max'] ?? $c['max']);
        }
        $errors = [];
        $names = Student::whereIn('id', collect($request->input('rows'))->pluck('student_id'))->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn ($st) => [$st->id => trim("{$st->first_name} {$st->last_name}")]);
        foreach ($request->input('rows') as $row) {
            foreach ((array) ($row['values'] ?? []) as $key => $v) {
                if ($v === null || $v === '' || ! isset($maxByKey[$key])) {
                    continue;
                }
                if (! is_numeric($v) || $v < 0 || $v > $maxByKey[$key]) {
                    $who = $names[$row['student_id']] ?? "Student #{$row['student_id']}";
                    $errors[] = "{$who}: {$v} is not between 0 and {$maxByKey[$key]}.";
                }
            }
        }
        if ($errors) {
            return response()->json(['message' => 'Some scores are out of range.', 'errors' => array_slice($errors, 0, 20)], 422);
        }

        $saved = 0;
        DB::transaction(function () use ($layout, $edits, $request, $ctx, $classStudents, $teacherId, $schoolId, $examCreatorId, &$saved) {
            // Create proposed columns on first save; real ones keep their id.
            $resolved = [];
            foreach ($layout['columns'] as $c) {
                $label = trim((string) ($edits[$c['key']]['label'] ?? $c['label'])) ?: $c['label'];
                $max = (float) ($edits[$c['key']]['max'] ?? $c['max']);
                $midTerm = (bool) ($edits[$c['key']]['mid_term'] ?? $c['mid_term'] ?? true);
                if ($c['exists']) {
                    // Existing CA columns can be renamed, re-scaled and ticked in/out of the mid-term result.
                    if ($c['kind'] === 'ca' && isset($edits[$c['key']])) {
                        $update = ['name' => $label, 'total_marks' => $max];
                        if (\Illuminate\Support\Facades\Schema::hasColumn('continuous_assessments', 'counts_for_mid_term')) {
                            $update['counts_for_mid_term'] = $midTerm;
                        }
                        ContinuousAssessment::whereKey((int) substr($c['key'], 3))->update($update);
                    }
                    $resolved[$c['key']] = $c;
                    continue;
                }
                if ($c['kind'] === 'ca') {
                    $ca = ContinuousAssessment::create([
                        'school_id' => $schoolId, 'subject_id' => $ctx['subject_id'], 'class_id' => $ctx['class_id'],
                        'term_id' => $ctx['term_id'], 'academic_year_id' => $ctx['academic_year_id'], 'teacher_id' => $teacherId,
                        'name' => $label, 'type' => 'test', 'total_marks' => $max, 'status' => 'published',
                    ] + (\Illuminate\Support\Facades\Schema::hasColumn('continuous_assessments', 'counts_for_mid_term') ? ['counts_for_mid_term' => $midTerm] : []));
                    $resolved[$c['key']] = ['kind' => 'ca', 'id' => $ca->id, 'max' => $max];
                } else {
                    $exam = Exam::create([
                        'school_id' => $schoolId, 'subject_id' => $ctx['subject_id'], 'class_id' => $ctx['class_id'],
                        'term_id' => $ctx['term_id'], 'academic_year_id' => $ctx['academic_year_id'],
                        'name' => $label, 'type' => 'exam', 'duration_minutes' => 60, 'total_marks' => $max,
                        'passing_marks' => round($max / 2, 2), 'start_date' => Carbon::now(), 'end_date' => Carbon::now(),
                        'is_cbt' => false, 'status' => 'completed', 'created_by' => $examCreatorId,
                    ]);
                    $resolved[$c['key']] = ['kind' => 'exam', 'id' => $exam->id, 'max' => $max];
                }
            }

            foreach ($request->input('rows') as $row) {
                $sid = (int) $row['student_id'];
                if (! in_array($sid, $classStudents, true)) {
                    continue;
                }
                foreach ((array) ($row['values'] ?? []) as $key => $v) {
                    $col = $resolved[$key] ?? null;
                    if (! $col) {
                        continue;
                    }
                    $id = $col['id'] ?? (int) substr($key, strpos($key, ':') + 1);
                    if ($col['kind'] === 'ca') {
                        if ($v === null || $v === '') {
                            DB::table('ca_scores')->where('continuous_assessment_id', $id)->where('student_id', $sid)->delete();
                            continue;
                        }
                        DB::table('ca_scores')->updateOrInsert(
                            ['continuous_assessment_id' => $id, 'student_id' => $sid],
                            ['score' => (float) $v, 'recorded_by' => $request->user()->id, 'updated_at' => now(), 'created_at' => now()]
                        );
                    } else {
                        if ($v === null || $v === '') {
                            continue;
                        }
                        ExamScoreSync::write(examId: $id, studentId: $sid, subjectId: (int) $ctx['subject_id'],
                            score: (float) $v, totalMarks: (float) $col['max'], recordedBy: $request->user()->id);
                    }
                    $saved++;
                }
            }
        });

        if ($saved > 0) {
            \App\Support\AuditLog::record('mark_sheet', (int) $ctx['subject_id'], 'scores_entered',
                'Entered ' . $saved . ' score(s): ' . (DB::table('subjects')->where('id', $ctx['subject_id'])->value('name') ?? 'a subject')
                . ' — ' . (DB::table('classes')->where('id', $ctx['class_id'])->value('name') ?? 'a class'));
        }

        return response()->json(['message' => "Saved {$saved} score(s)."] + $this->show($request)->getData(true));
    }

    /**
     * POST /assessments/marksheet/copy-columns {class_id, subject_id, term_id, academic_year_id?, subject_ids?}
     * Give the class's other subjects this sheet's columns (e.g. 1st CA 20, 2nd CA 20, Exam 60) in one go.
     * Subjects that already have scores this term keep their own columns.
     */
    public function copyColumns(Request $request): JsonResponse
    {
        if (! self::canEditColumns($request->user())) {
            return response()->json(['message' => 'Only the school administrator sets the mark sheet columns (Result Settings).'], 403);
        }
        $ctx = $this->context($request);
        if ($ctx instanceof JsonResponse) {
            return $ctx;
        }
        $hasMid = \Illuminate\Support\Facades\Schema::hasColumn('continuous_assessments', 'counts_for_mid_term');
        $source = ContinuousAssessment::where('class_id', $ctx['class_id'])->where('subject_id', $ctx['subject_id'])
            ->where('term_id', $ctx['term_id'])->orderBy('assessment_date')->orderBy('id')->get();
        $theory = Exam::where('class_id', $ctx['class_id'])->where('subject_id', $ctx['subject_id'])->where('term_id', $ctx['term_id'])
            ->where('academic_year_id', $ctx['academic_year_id'])->where('is_cbt', false)->tap(fn ($q) => \App\Support\ExamScope::counted($q))
            ->where(fn ($q) => $q->whereNull('type')->orWhereIn('type', ['exam', 'test']))->orderBy('id')->first();
        if ($source->isEmpty()) {
            return response()->json(['message' => 'Save this subject\'s mark sheet first, then copy its columns.'], 422);
        }

        $targets = Subject::where('class_id', $ctx['class_id'])->where('id', '!=', $ctx['subject_id'])
            ->when($request->filled('subject_ids'), fn ($q) => $q->whereIn('id', (array) $request->input('subject_ids')))->get(['id', 'name', 'teacher_id']);
        $schoolId = School::first()?->id;
        $teacherId = DB::table('teachers')->where('user_id', $request->user()->id)->value('id');
        $copied = [];
        $kept = [];
        DB::transaction(function () use ($targets, $source, $theory, $ctx, $request, $schoolId, $teacherId, $hasMid, &$copied, &$kept) {
            foreach ($targets as $sub) {
                if ($this->assertCanManageSubjectResource($request->user(), (int) $sub->id, (int) $ctx['class_id'], 'mark sheet')) {
                    continue; // not one of this teacher's subjects
                }
                $existing = ContinuousAssessment::where('class_id', $ctx['class_id'])->where('subject_id', $sub->id)->where('term_id', $ctx['term_id'])->pluck('id');
                $exams = Exam::where('class_id', $ctx['class_id'])->where('subject_id', $sub->id)->where('term_id', $ctx['term_id'])
                    ->where('academic_year_id', $ctx['academic_year_id'])->tap(fn ($q) => \App\Support\ExamScope::counted($q))->pluck('id');
                $hasScores = ($existing->isNotEmpty() && DB::table('ca_scores')->whereIn('continuous_assessment_id', $existing)->exists())
                    || ($exams->isNotEmpty() && \Illuminate\Support\Facades\Schema::hasTable('exam_submissions') && DB::table('exam_submissions')->whereIn('exam_id', $exams)->exists());
                if ($hasScores) {
                    $kept[] = $sub->name;
                    continue;
                }
                ContinuousAssessment::whereIn('id', $existing)->delete();
                foreach ($source as $ca) {
                    ContinuousAssessment::create([
                        'school_id' => $schoolId, 'subject_id' => $sub->id, 'class_id' => $ctx['class_id'],
                        'term_id' => $ctx['term_id'], 'academic_year_id' => $ctx['academic_year_id'], 'teacher_id' => $sub->teacher_id ?: $teacherId,
                        'name' => $ca->name, 'type' => $ca->type ?: 'test', 'total_marks' => $ca->total_marks, 'status' => 'published',
                    ] + ($hasMid ? ['counts_for_mid_term' => (bool) $ca->counts_for_mid_term] : []));
                }
                if ($theory) {
                    $own = Exam::whereIn('id', $exams)->where('is_cbt', false)->first();
                    if ($own) {
                        $own->update(['total_marks' => $theory->total_marks, 'passing_marks' => round($theory->total_marks / 2, 2)]);
                    } else {
                        $creator = $teacherId ?: $sub->teacher_id ?: DB::table('teachers')->orderBy('id')->value('id');
                        if ($creator) {
                            Exam::create([
                                'school_id' => $schoolId, 'subject_id' => $sub->id, 'class_id' => $ctx['class_id'],
                                'term_id' => $ctx['term_id'], 'academic_year_id' => $ctx['academic_year_id'],
                                'name' => $theory->name, 'type' => 'exam', 'duration_minutes' => $theory->duration_minutes ?: 60,
                                'total_marks' => $theory->total_marks, 'passing_marks' => round($theory->total_marks / 2, 2),
                                'start_date' => Carbon::now(), 'end_date' => Carbon::now(), 'is_cbt' => false, 'status' => 'completed', 'created_by' => $creator,
                            ]);
                        }
                    }
                }
                $copied[] = $sub->name;
            }
        });
        if ($copied) {
            \App\Support\AuditLog::record('mark_sheet', (int) $ctx['subject_id'], 'columns_copied',
                'Copied mark sheet columns to ' . count($copied) . ' subject(s) — ' . (DB::table('classes')->where('id', $ctx['class_id'])->value('name') ?? 'a class'));
        }

        return response()->json([
            'message' => count($copied) . ' subject(s) now use these columns.'
                . ($kept ? ' Kept their own columns (scores already entered): ' . implode(', ', $kept) . '.' : ''),
            'copied' => $copied, 'kept' => $kept,
        ]);
    }

    /**
     * Nobody changes the CA / exam columns on the mark sheet — not the admin either: what is set in
     * Result Settings binds every class and subject (Result Settings → Apply marks to every subject).
     */
    public static function canEditColumns($user): bool
    {
        return false;
    }

    /** School leadership (Result Settings actions). */
    public static function isLeadership($user): bool
    {
        $lead = ['super_admin', 'school_admin', 'principal', 'vice_principal', 'admin'];

        return $user && (in_array($user->role, $lead, true) || array_intersect(\App\Support\UserEffectiveRoles::forUser($user), $lead) !== []);
    }

    /** Subjects graded without scores: the teacher picks a grade for each student. */
    public static function isGradeOnly(int $subjectId): bool
    {
        return \Illuminate\Support\Facades\Schema::hasColumn('subjects', 'grade_only')
            && \Illuminate\Support\Facades\Schema::hasTable('subject_grades')
            && (bool) DB::table('subjects')->where('id', $subjectId)->value('grade_only');
    }

    /** The grades a grade-only subject can be given: its own scale, else the class's, else the school default. */
    public static function gradeOptions(int $subjectId, int $classId): array
    {
        $scaleId = DB::table('subjects')->where('id', $subjectId)->value('grading_system_id');
        if (! $scaleId) {
            $cfg = ResultReportBuilder::resolveConfigForClass($classId, (int) (School::first()?->id ?? 0));
            $scaleId = $cfg?->grading_system_id;
        }
        $scale = $scaleId ? \App\Models\GradingSystem::find($scaleId) : \App\Models\GradingSystem::where('is_default', true)->first();
        $bounds = collect($scale?->grade_boundaries ?? [])->sortByDesc(fn ($b) => (float) ($b['min'] ?? 0))->values();

        return $bounds->map(fn ($b) => ['grade' => (string) ($b['grade'] ?? ''), 'remark' => (string) ($b['remark'] ?? '')])
            ->filter(fn ($o) => $o['grade'] !== '')->values()->all();
    }

    private function showGrades(Request $request, array $ctx): JsonResponse
    {
        $students = Student::where('class_id', $ctx['class_id'])
            ->when($request->filled('arm_id'), fn ($q) => $q->where('arm_id', (int) $request->arm_id))
            ->when($ctx['arm_limit'] ?? null, fn ($q, $arms) => $q->whereIn('arm_id', $arms))
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))
            ->orderBy('first_name')->orderBy('last_name')->get(['id', 'first_name', 'last_name', 'admission_number']);
        $grades = DB::table('subject_grades')->where('subject_id', $ctx['subject_id'])->where('term_id', $ctx['term_id'])
            ->whereIn('student_id', $students->pluck('id'))->get()->keyBy('student_id');

        return response()->json([
            'mode' => 'grade', 'columns' => [], 'ca_weight' => 0, 'exam_weight' => 0,
            'options' => self::gradeOptions((int) $ctx['subject_id'], (int) $ctx['class_id']),
            'academic_year_id' => (int) $ctx['academic_year_id'],
            'can_edit_columns' => self::canEditColumns($request->user()),
            'rows' => $students->map(fn ($s) => [
                'student_id' => $s->id, 'name' => trim("{$s->first_name} {$s->last_name}"), 'admission_number' => $s->admission_number,
                'grade' => $grades[$s->id]->grade ?? null, 'values' => (object) [],
            ])->values(),
        ]);
    }

    private function saveGrades(Request $request, array $ctx): JsonResponse
    {
        $request->validate(['rows' => 'required|array', 'rows.*.student_id' => 'required|integer', 'rows.*.grade' => 'nullable|string|max:50']);
        $options = collect(self::gradeOptions((int) $ctx['subject_id'], (int) $ctx['class_id']))->keyBy('grade');
        $inClass = Student::where('class_id', $ctx['class_id'])->when($ctx['arm_limit'] ?? null, fn ($q, $arms) => $q->whereIn('arm_id', $arms))->pluck('id')->map(fn ($x) => (int) $x)->all();
        $saved = 0;
        foreach ($request->input('rows') as $row) {
            $sid = (int) $row['student_id'];
            if (! in_array($sid, $inClass, true)) {
                continue;
            }
            $key = ['student_id' => $sid, 'subject_id' => $ctx['subject_id'], 'term_id' => $ctx['term_id']];
            $g = trim((string) ($row['grade'] ?? ''));
            if ($g === '') {
                DB::table('subject_grades')->where($key)->delete();
                continue;
            }
            if ($options->isNotEmpty() && ! $options->has($g)) {
                return response()->json(['message' => "\"{$g}\" is not one of this subject's grades."], 422);
            }
            DB::table('subject_grades')->updateOrInsert($key, [
                'grade' => $g, 'remark' => $options[$g]['remark'] ?? null, 'academic_year_id' => $ctx['academic_year_id'],
                'recorded_by' => $request->user()->id, 'updated_at' => now(), 'created_at' => now(),
            ]);
            $saved++;
        }
        if ($saved) {
            \App\Support\AuditLog::record('mark_sheet', (int) $ctx['subject_id'], 'grades_entered', "Entered {$saved} grade(s): "
                . (DB::table('subjects')->where('id', $ctx['subject_id'])->value('name') ?? 'a subject') . ' — ' . (DB::table('classes')->where('id', $ctx['class_id'])->value('name') ?? ''));
        }

        return response()->json(['message' => "Saved {$saved} grade(s)."] + $this->showGrades($request, $ctx)->getData(true));
    }
}
