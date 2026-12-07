<?php

namespace App\Http\Controllers;

use App\Models\Subject;
use App\Models\School;
use App\Models\Student;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class SubjectController extends Controller
{
    /**
     * List all subjects for the current school.
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $query = Subject::with([
                    'department:id,name',
                    'teacher:id,first_name,last_name,employee_id',
                    'teachers:id,first_name,last_name,employee_id',
                    'class:id,name,level',
                ])
                ->orderBy('name')
                // ?class_id= : only that class's subjects (pages asked for this but got all 91).
                ->when($request->filled('class_id'), fn ($q) => $q->where('class_id', (int) $request->class_id));

            $subjectIds = $this->accessibleSubjectIds($request->user());
            if ($subjectIds !== null) {
                if ($subjectIds === []) {
                    return response()->json(['data' => []]);
                }
                $query->whereIn('id', $subjectIds);
            }

            $subjects = $query->get();

            // Teachers per arm: [{teacher_id, name, arm_id, arm_name}] (arm null = the whole class).
            if (\Illuminate\Support\Facades\Schema::hasColumn('teacher_subjects', 'arm_id') && $subjects->isNotEmpty()) {
                $rows = \Illuminate\Support\Facades\DB::table('teacher_subjects')
                    ->join('teachers', 'teachers.id', '=', 'teacher_subjects.teacher_id')
                    ->leftJoin('arms', 'arms.id', '=', 'teacher_subjects.arm_id')
                    ->whereIn('teacher_subjects.subject_id', $subjects->pluck('id'))->where('teacher_subjects.status', 'active')
                    ->get(['teacher_subjects.subject_id', 'teacher_subjects.teacher_id', 'teachers.first_name', 'teachers.last_name', 'teacher_subjects.arm_id', 'arms.name as arm_name'])
                    ->groupBy('subject_id');
                $subjects->each(fn ($s) => $s->setAttribute('teacher_assignments', ($rows[$s->id] ?? collect())->map(fn ($r) => [
                    'teacher_id' => (int) $r->teacher_id, 'name' => trim("{$r->first_name} {$r->last_name}"),
                    'arm_id' => $r->arm_id ? (int) $r->arm_id : null, 'arm_name' => $r->arm_name,
                ])->values()));
            }

            // Add counts safely – pivot/related tables may not exist on a fresh tenant
            try {
                $subjects->loadCount(['students', 'assignments', 'exams']);
            } catch (\Exception $e) {
                $subjects->each(function ($s) {
                    $s->setAttribute('students_count',    0);
                    $s->setAttribute('assignments_count', 0);
                    $s->setAttribute('exams_count',       0);
                });
            }

            return response()->json(['data' => $subjects]);
        } catch (\Exception $e) {
            report($e);
            return response()->json([
                'error'   => 'Failed to fetch subjects',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Create a new subject.
     */
    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'academic.manage')) {
            return $denied;
        }

        $request->validate([
            'name'          => 'required|string|max:255',
            'code'          => 'nullable|string|max:20',
            'description'   => 'nullable|string|max:1000',
            'department_id' => 'nullable|exists:departments,id',
            'class_id'      => 'nullable|exists:classes,id',
            'class_ids'     => 'nullable|array|min:1',
            'class_ids.*'   => 'exists:classes,id',
            'teacher_id'    => 'nullable|exists:teachers,id',
            'credits'       => 'nullable|integer|min:1',
            'is_optional'   => 'nullable|boolean',
        ]);

        $school = School::first();
        if (! $school) {
            return response()->json(['error' => 'School not found'], 400);
        }

        // Pinned to exactly one class: single subject, as before.
        if ($request->filled('class_id') && ! $request->filled('class_ids')) {
            $subject = Subject::create([
                'school_id'     => $school->id,
                'name'          => $request->input('name'),
                'code'          => $this->resolveCode($request->input('code'), $request->input('name')),
                'description'   => $request->input('description'),
                'department_id' => $request->input('department_id'),
                'class_id'      => $request->input('class_id'),
                'teacher_id'    => $request->input('teacher_id'),
                'credits'       => $request->input('credits', 1),
                'is_optional'   => (bool) $request->boolean('is_optional'),
            ]);

            $this->syncPrimaryTeacherAssignment($subject, $request->input('teacher_id'));

            $subject->load([
                'department:id,name',
                'teacher:id,first_name,last_name,employee_id',
                'class:id,name,level',
            ]);

            return response()->json([
                'message' => 'Subject created successfully.',
                'subject' => $subject,
            ], 201);
        }

        // Multiple classes checked, or none at all ("All classes"): one
        // subject row per class, exactly like Assign Fee by Class does for
        // fees — each class's copy is independent from there (its own
        // teacher, own optional/mandatory flag), which matches how a
        // subject is actually taught in practice (a different teacher per
        // class is common; nothing elsewhere in the app treats one
        // class-agnostic row as "applies everywhere" anyway).
        if ($request->filled('class_ids')) {
            $classes = \App\Models\ClassModel::where('school_id', $school->id)
                ->whereIn('id', $request->input('class_ids'))
                ->orderBy('name')->get(['id']);
        } else {
            $classes = \App\Models\ClassModel::where('school_id', $school->id)->orderBy('name')->get(['id']);
        }

        if ($classes->isEmpty()) {
            return response()->json(['error' => 'No classes exist yet. Create a class before adding an "All classes" subject.'], 422);
        }

        $baseCode = $request->input('code')
            ? strtoupper($request->input('code'))
            : (strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $request->input('name')), 0, 6)) ?: 'SUB');

        $created = [];
        foreach ($classes as $cls) {
            $code = $baseCode;
            $n = 1;
            while (Subject::where('code', $code)->exists()) {
                $n++;
                $code = $baseCode . '-' . $n;
            }

            $subject = Subject::create([
                'school_id'     => $school->id,
                'name'          => $request->input('name'),
                'code'          => $code,
                'description'   => $request->input('description'),
                'department_id' => $request->input('department_id'),
                'class_id'      => $cls->id,
                'teacher_id'    => $request->input('teacher_id'),
                'credits'       => $request->input('credits', 1),
                'is_optional'   => (bool) $request->boolean('is_optional'),
            ]);
            $this->syncPrimaryTeacherAssignment($subject, $request->input('teacher_id'));
            $subject->load([
                'department:id,name',
                'teacher:id,first_name,last_name,employee_id',
                'class:id,name,level',
            ]);
            $created[] = $subject;
        }

        return response()->json([
            'message'  => count($created) . ' subject(s) created — one per class.',
            'subjects' => $created,
        ], 201);
    }

    /**
     * Show a single subject with full relationships.
     */
    public function show(Subject $subject): JsonResponse
    {
        $subject->load([
            'department:id,name',
            'teacher:id,first_name,last_name,employee_id',
            'class:id,name,level',
        ]);
        $subject->loadCount(['students', 'assignments', 'exams']);

        return response()->json(['subject' => $subject]);
    }

    /**
     * Update a subject.
     */
    public function update(Request $request, Subject $subject): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'academic.manage')) {
            return $denied;
        }

        $request->validate([
            'name'          => 'sometimes|string|max:255',
            'code'          => 'nullable|string|max:20',
            'description'   => 'nullable|string|max:1000',
            'department_id' => 'nullable|exists:departments,id',
            'class_id'      => 'nullable|exists:classes,id',
            'teacher_id'    => 'nullable|exists:teachers,id',
            'credits'       => 'nullable|integer|min:1',
            'status'        => 'nullable|in:active,inactive',
            'is_optional'   => 'nullable|boolean',
        ]);

        $updateData = $request->only([
            'name', 'description', 'department_id',
            'class_id', 'teacher_id', 'credits', 'status',
        ]);
        if ($request->has('is_optional')) {
            $updateData['is_optional'] = (bool) $request->boolean('is_optional');
        }
        // Graded without scores: a grade per student, left out of totals and averages.
        if ($request->has('grade_only') && \Illuminate\Support\Facades\Schema::hasColumn('subjects', 'grade_only')) {
            $updateData['grade_only'] = (bool) $request->boolean('grade_only');
        }
        // Special subject graded on its own scale (empty = the class's usual scale).
        if ($request->has('grading_system_id') && \Illuminate\Support\Facades\Schema::hasColumn('subjects', 'grading_system_id')) {
            $gs = $request->input('grading_system_id');
            $updateData['grading_system_id'] = ($gs && \App\Models\GradingSystem::whereKey((int) $gs)->exists()) ? (int) $gs : null;
        }

        // Resolve code: use provided value, regenerate if blank, skip if not sent
        if ($request->has('code')) {
            $updateData['code'] = $this->resolveCode(
                $request->input('code'),
                $request->input('name', $subject->name),
                $subject->id
            );
        }

        $subject->update($updateData);

        if ($request->filled('teacher_id')) {
            $this->syncPrimaryTeacherAssignment($subject, $request->input('teacher_id'));
        }

        $subject->load([
            'department:id,name',
            'teacher:id,first_name,last_name,employee_id',
            'class:id,name,level',
        ]);

        return response()->json([
            'message' => 'Subject updated successfully.',
            'subject' => $subject,
        ]);
    }

    /**
     * Picking a "Teacher" in the Subject form only ever wrote subjects.teacher_id
     * (a display-only "primary teacher" field) — every actual access check
     * (CA/exam/assignment rosters and management rights, via
     * Controller::accessibleStudentIds()/assertCanManageSubjectResource())
     * consults the separate teacher_subjects pivot instead, which nothing here
     * ever touched. A school that only used this obvious field — rather than
     * the separate "Manage Teachers" dialog that does write the pivot — got a
     * subject teacher who could see the subject in their list but had no
     * roster and couldn't record CA scores or manage its exams at all.
     * Grants (never revokes, so a manually added co-teacher via "Manage
     * Teachers" is never silently dropped just because the primary teacher
     * changed) the same access that flow already gives.
     */
    private function syncPrimaryTeacherAssignment(Subject $subject, $teacherId): void
    {
        if (! $teacherId) {
            return;
        }

        $match = [
            'teacher_id' => $teacherId,
            'subject_id' => $subject->id,
            'class_id'   => $subject->class_id,
        ];

        if (\Illuminate\Support\Facades\DB::table('teacher_subjects')->where($match)->exists()) {
            \Illuminate\Support\Facades\DB::table('teacher_subjects')->where($match)->update([
                'status'     => 'active',
                'updated_at' => now(),
            ]);

            return;
        }

        \Illuminate\Support\Facades\DB::table('teacher_subjects')->insert($match + [
            'status'     => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Delete a subject. Blocked if exams or assignments reference it.
     */
    public function destroy(Request $request, Subject $subject): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'academic.manage')) {
            return $denied;
        }

        $examCount   = $subject->exams()->count();
        $assignCount = $subject->assignments()->count();

        if ($examCount > 0 || $assignCount > 0) {
            return response()->json([
                'error'             => 'Cannot delete subject',
                'message'           => "Remove the {$examCount} exam(s) and {$assignCount} assignment(s) linked to this subject first.",
                'exams_count'       => $examCount,
                'assignments_count' => $assignCount,
            ], 422);
        }

        $subject->delete();
        return response()->json(['message' => 'Subject deleted.']);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────────

    /**
     * Return the provided code, or auto-derive one from the subject name.
     * Keeps trying suffixes (1, 2, …) until unique.
     */
    private function resolveCode(?string $code, string $name, ?int $excludeId = null): string
    {
        if ($code && $code !== '') {
            return strtoupper($code);
        }

        // Build base from name: strip non-alphanumeric, uppercase, max 6 chars
        $base = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name), 0, 6));
        if ($base === '') $base = 'SUB';

        $candidate = $base;
        $i = 1;

        $query = fn ($c) => Subject::where('code', $c)
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId));

        while ($query($candidate)->exists()) {
            $candidate = $base . $i;
            $i++;
        }

        return $candidate;
    }

    // ── Enrollment ──────────────────────────────────────────────────────────────

    /**
     * List students enrolled in this subject.
     * GET /subjects/{subject}/students
     */
    public function enrolledStudents(Request $request, Subject $subject): JsonResponse
    {
        $students = $subject->students()
            ->when($request->filled('arm_id'), fn ($q) => $q->where('students.arm_id', (int) $request->arm_id))
            ->with(['class:id,name', 'arm:id,name'])
            ->select('students.id', 'students.first_name', 'students.last_name',
                     'students.admission_number', 'students.class_id', 'students.arm_id', 'students.status')
            ->withPivot('status')
            ->orderBy('students.first_name')
            ->get()
            ->map(function ($s) {
                return [
                    'id'               => $s->id,
                    'full_name'        => trim("{$s->first_name} {$s->last_name}"),
                    'admission_number' => $s->admission_number,
                    'class'            => $s->class?->name,
                    'arm'              => $s->arm?->name,
                    'status'           => $s->pivot->status,
                    'student_status'   => $s->status,
                ];
            });

        return response()->json([
            'subject'  => ['id' => $subject->id, 'name' => $subject->name],
            'students' => $students,
            'total'    => $students->count(),
        ]);
    }

    /**
     * Enroll students in a subject.
     *
     * POST /subjects/{subject}/enroll
     *
     * Body options (use one):
     *   { "class_id": 3 }                   → enroll all active students in that class
     *   { "class_id": 3, "arm_id": 2 }      → enroll all active students in class + arm
     *   { "student_ids": [1, 4, 7] }         → enroll specific students
     */
    public function enroll(Request $request, Subject $subject): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'academic.manage')) {
            return $denied;
        }

        $request->validate([
            'class_id'    => 'nullable|exists:classes,id',
            'arm_id'      => 'nullable|exists:arms,id',
            'student_ids' => 'nullable|array',
            'student_ids.*' => 'exists:students,id',
        ]);

        if (! $request->filled('class_id') && ! $request->filled('student_ids')) {
            return response()->json([
                'error' => 'Provide either class_id or student_ids to enroll.',
            ], 422);
        }

        // Subjects pinned to a specific class can only enrol students from that class.
        if ($subject->class_id) {
            if ($request->filled('class_id') && (int) $request->class_id !== (int) $subject->class_id) {
                return response()->json([
                    'error' => "This subject is pinned to \"{$subject->class?->name}\" — students must be enrolled from that class.",
                ], 422);
            }
            if ($request->filled('student_ids')) {
                $outsideClass = Student::whereIn('id', $request->student_ids)
                    ->where('class_id', '!=', $subject->class_id)
                    ->pluck('id');
                if ($outsideClass->isNotEmpty()) {
                    return response()->json([
                        'error' => "This subject is pinned to \"{$subject->class?->name}\" — {$outsideClass->count()} selected student(s) belong to a different class.",
                    ], 422);
                }
            }
        }

        if ($request->filled('class_id') && $subject->is_optional) {
            return response()->json([
                'error' => 'This is an optional subject. Enroll students individually instead of bulk class enrollment.',
            ], 422);
        }

        $studentIds = collect();

        if ($request->filled('class_id')) {
            $query = Student::where('class_id', $request->class_id)
                ->where('status', 'active');
            if ($request->filled('arm_id')) {
                $query->where('arm_id', $request->arm_id);
            }
            $studentIds = $query->pluck('id');
        } elseif ($request->filled('student_ids')) {
            $studentIds = collect($request->student_ids);
        }

        if ($studentIds->isEmpty()) {
            return response()->json(['message' => 'No students found to enroll.', 'enrolled' => 0]);
        }

        // syncWithoutDetaching keeps existing enrollments intact
        $pivotData = $studentIds->mapWithKeys(fn ($id) => [$id => ['status' => 'active']])->all();
        $subject->students()->syncWithoutDetaching($pivotData);

        return response()->json([
            'message'  => "Enrolled {$studentIds->count()} student(s) in {$subject->name}.",
            'enrolled' => $studentIds->count(),
        ]);
    }

    /**
     * Unenroll a single student from this subject.
     * DELETE /subjects/{subject}/students/{studentId}
     */
    public function unenroll(Subject $subject, int $studentId): JsonResponse
    {
        $subject->students()->detach($studentId);

        return response()->json([
            'message' => 'Student removed from subject.',
        ]);
    }
}
