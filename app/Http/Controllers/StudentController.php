<?php

namespace App\Http\Controllers;

use App\Models\Student;
use App\Models\School;
use App\Models\ClassModel;
use App\Models\Arm;
use App\Models\User;
use App\Models\Guardian;
use App\Models\Attendance;
use App\Models\Result;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\DashboardController;
use App\Jobs\SendEmailJob;
use Illuminate\Validation\Rule;

class StudentController extends Controller
{
    use \App\Http\Controllers\Concerns\ManagesGuardianAccounts;

    /**
     * Get all students with pagination and filters
     */
    public function index(Request $request): JsonResponse
    {
        try {
            $user  = $request->user();

            // Security staff use gate lookup — never the full paginated roster.
            if ($this->isSecurityGateRole($user)) {
                return response()->json([
                    'error' => 'Use Security → Student lookup to search by name or admission number.',
                ], 403);
            }

            // 'guardians' is eager-loaded here (not just on show()) because the
            // Students screen reuses a row from this list to populate both the
            // profile view and the edit form — it never calls GET /students/{id}
            // — so guardian info was silently missing everywhere except a
            // direct single-record fetch.
            $query = Student::with(['school', 'class', 'arm', 'user', 'guardians']);

            // ── Row-level scoping ────────────────────────────────────────────
            $ownId = $this->ownStudentId($user);
            if ($ownId !== null) {
                // Students may only see their own record via this endpoint
                $query->where('id', $ownId);
            } else {
                $studentIds = $this->accessibleStudentIds($user);
                if ($studentIds !== null) {
                    if ($studentIds === []) {
                        $query->whereRaw('1 = 0');
                    } else {
                        $query->whereIn('id', $studentIds);
                    }
                }
                // Admin (null): no restriction applied
            }

            // Apply caller-supplied filters (class_id request param is allowed
            // but cannot widen the scope established above)
            if ($request->has('class_id')) {
                $query->where('class_id', $request->class_id);
            }

            if ($request->has('arm_id')) {
                $query->where('arm_id', $request->arm_id);
            }

            if ($request->has('status')) {
                $query->where('status', $request->status);
            }

            if ($request->has('search')) {
                $search = $request->search;
                // Every word must match a name (so "Ada Obi" or "Obi Ada" both find her).
                \App\Support\NameSearch::apply($query, $search, ['first_name', 'last_name', 'middle_name', 'admission_number', 'email']);
            }

            $students = $query->paginate($request->get('per_page', 15));

            // Driver/cleaner/caterer use this for directory/pickup lookups —
            // strip medical info, parent contact details, and home address,
            // which they have no legitimate need for.
            if (in_array($user->role, ['driver', 'cleaner', 'caterer'], true)) {
                $students->getCollection()->transform(fn (Student $s) => [
                    'id' => $s->id,
                    'full_name' => trim("{$s->first_name} {$s->middle_name} {$s->last_name}"),
                    'admission_number' => $s->admission_number,
                    'gender' => $s->gender,
                    'status' => $s->status,
                    'profile_picture' => $s->profile_picture,
                    'class' => $s->class ? ['id' => $s->class->id, 'name' => $s->class->name] : null,
                    'arm' => $s->arm ? ['id' => $s->arm->id, 'name' => $s->arm->name] : null,
                ]);
            }

            // Summary counts (scoped to the same filters, minus pagination)
            $baseQuery = Student::query();
            if ($ownId !== null) {
                $baseQuery->where('id', $ownId);
            } elseif (isset($classIds) && $classIds !== null) {
                $baseQuery->whereIn('class_id', $classIds);
            }
            $summary = [
                'total'     => $baseQuery->count(),
                'active'    => (clone $baseQuery)->where('status', 'active')->count(),
                'inactive'  => (clone $baseQuery)->where('status', 'inactive')->count(),
                'graduated' => (clone $baseQuery)->where('status', 'graduated')->count(),
            ];

            return response()->json([
                'data' => $students->items(),
                'summary' => $summary,
                'links' => [
                    'first' => $students->url(1),
                    'last' => $students->url($students->lastPage()),
                    'prev' => $students->previousPageUrl(),
                    'next' => $students->nextPageUrl(),
                ],
                'meta' => [
                    'current_page' => $students->currentPage(),
                    'from' => $students->firstItem(),
                    'last_page' => $students->lastPage(),
                    'per_page' => $students->perPage(),
                    'to' => $students->lastItem(),
                    'total' => $students->total(),
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'data' => [],
                'links' => [],
                'meta' => [
                    'current_page' => 1,
                    'from' => null,
                    'last_page' => 1,
                    'per_page' => 15,
                    'to' => null,
                    'total' => 0,
                ]
            ]);
        }
    }

    /**
     * Get specific student by ID
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $student = Student::with(['school', 'class', 'arm', 'user', 'subjects', 'guardians'])
            ->find($id);

        if (!$student) {
            return response()->json(['error' => 'Student not found'], 404);
        }

        $user = $request->user();

        if ($this->isSecurityGateRole($user)) {
            return response()->json([
                'id' => $student->id,
                'full_name' => trim("{$student->first_name} {$student->middle_name} {$student->last_name}"),
                'admission_number' => $student->admission_number,
                'gender' => $student->gender,
                'status' => $student->status,
                'profile_picture' => $student->profile_picture,
                'attendance_code' => $student->attendance_code,
                'phone' => $student->phone,
                'class' => $student->class ? ['id' => $student->class->id, 'name' => $student->class->name] : null,
                'arm' => $student->arm ? ['id' => $student->arm->id, 'name' => $student->arm->name] : null,
            ]);
        }

        // Driver/cleaner/caterer reach this route for directory lookups (pickup
        // lists, etc.) — they have no legitimate need for medical info, parent
        // contact details, or home address, so give them the same minimal shape
        // as the security gate rather than the full model.
        if (in_array($user->role, ['driver', 'cleaner', 'caterer'], true)) {
            return response()->json([
                'id' => $student->id,
                'full_name' => trim("{$student->first_name} {$student->middle_name} {$student->last_name}"),
                'admission_number' => $student->admission_number,
                'gender' => $student->gender,
                'status' => $student->status,
                'profile_picture' => $student->profile_picture,
                'class' => $student->class ? ['id' => $student->class->id, 'name' => $student->class->name] : null,
                'arm' => $student->arm ? ['id' => $student->arm->id, 'name' => $student->arm->name] : null,
            ]);
        }

        // ── Row-level scoping ────────────────────────────────────────────────
        $ownId = $this->ownStudentId($user);
        if ($ownId !== null && $ownId !== $student->id) {
            return $this->forbiddenResponse('You may only view your own record.');
        }

        if ($ownId === null) {
            if (! $this->studentWithinScope($user, (int) $student->id)) {
                return $this->forbiddenResponse('You do not have access to this student record.');
            }
        }

        return response()->json($student);
    }

    /**
     * Create new student with auto-generated admission number, email, and username
     */
    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'student.create')) {
            return $denied;
        }

        $validator = Validator::make($request->all(), [
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'middle_name' => 'nullable|string|max:255',
            'class_id' => 'required|exists:classes,id',
            'arm_id' => 'nullable|exists:arms,id',
            'date_of_birth' => 'required|date',
            'gender' => 'required|in:male,female,other',
            'phone' => 'nullable|string|max:20',
            'address' => 'nullable|string|max:500',
            'nationality'     => 'nullable|string|max:100',
            'state_of_origin' => 'nullable|string|max:100',
            'religion'        => 'nullable|string|max:100',
            'blood_group' => 'nullable|string|max:10',
            'parent_name' => 'nullable|string|max:255',
            'parent_phone' => 'nullable|string|max:20',
            'parent_email' => 'nullable|email|max:255',
            'emergency_contact' => 'nullable|string|max:20',
            'medical_info' => 'nullable|array',
            'transport_info' => 'nullable|array',
            'hostel_info' => 'nullable|array',
            // From the school's admission register: Compasse does not make one up.
            'admission_number' => 'required|string|max:64|unique:students,admission_number',
            'email' => ['nullable', 'email', 'max:255', Rule::unique('students', 'email'), Rule::unique('users', 'email')],
            'profile_picture' => 'nullable|string|max:2048',
            'guardians' => 'nullable|array',
            'guardians.*.first_name' => 'nullable|string|max:255',
            'guardians.*.last_name' => 'nullable|string|max:255',
            'guardians.*.email' => 'nullable|email|max:255',
            'guardians.*.phone' => 'nullable|string|max:20',
            'guardians.*.relationship' => 'nullable|string|max:255',
            'guardians.*.is_primary' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors()
            ], 422);
        }

        // A teacher granted student.create enrols into their own classes only.
        $actor = $request->user() ?: auth()->user();
        $allowedClasses = $actor ? $this->accessibleClassIds($actor) : null;
        if ($allowedClasses !== null && ! in_array((int) $request->class_id, array_map('intval', $allowedClasses), true)) {
            return $this->forbiddenResponse('You can only enrol students into your own class.');
        }

        try {
            DB::beginTransaction();
            $pendingGuardianEmails = [];

            // Auto-get school_id from tenant context (no need to pass it in request)
            $schoolId = $this->getSchoolIdFromTenant($request);
            if (!$schoolId) {
                return response()->json([
                    'error' => 'School not found',
                    'message' => 'Unable to determine school from tenant context'
                ], 400);
            }

            // Merge school_id into request data
            $studentData = array_merge($request->all(), ['school_id' => $schoolId]);
            if (($studentData['email'] ?? null) === '') {
                unset($studentData['email']);
            }
            if (($studentData['admission_number'] ?? null) === '') {
                unset($studentData['admission_number']);
            }

            // Create student with auto-generation
            $student = Student::createWithAutoGeneration($studentData);

            $school = $this->getSchoolFromRequest($request);

            // Create/assign guardians if provided (max 2). A parent with no email still gets an account:
            // a made-up address on the school's domain (never emailed) and a username to sign in with.
            if ($request->has('guardians') && is_array($request->guardians)) {
                $guardiansData = array_values(array_filter(
                    array_slice($request->guardians, 0, 2),
                    fn (array $g) => ! empty($g['first_name'] ?? null) && ! empty($g['last_name'] ?? null)
                ));
                foreach ($guardiansData as &$g) {
                    if (empty($g['email'])) {
                        $clean = fn ($v) => strtolower(preg_replace('/[^a-zA-Z]/', '', (string) $v)) ?: 'parent';
                        $g['email'] = $clean($g['first_name']) . '.' . $clean($g['last_name']) . random_int(100, 99999) . '@' . \App\Support\SchoolEmailDomain::for($school);
                    }
                    $g['relationship'] ??= 'Guardian';
                }
                unset($g);

                foreach ($guardiansData as $index => $guardianData) {
                    $result = $this->createOrFindGuardian($guardianData, $schoolId, $school);
                    $guardian = $result['guardian'];

                    if ($result['credential_email'] !== null) {
                        $pendingGuardianEmails[] = $result['credential_email'];
                    }

                    // Attach guardian to student
                    $student->guardians()->attach($guardian->id, [
                        'relationship' => $guardianData['relationship'],
                        'is_primary' => $guardianData['is_primary'] ?? ($index === 0), // First guardian is primary by default
                        'emergency_contact' => $guardianData['emergency_contact'] ?? true,
                    ]);
                }
            }

            DB::commit();

            DashboardController::bustCache();

            $defaultPassword = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $student->last_name)) ?: 'student123';

            // Credential emails are queued (async) — enrollment must not fail if the queue is down.
            try {
                foreach ($pendingGuardianEmails as $email) {
                    SendEmailJob::dispatch(
                        to:      $email['to'],
                        subject: $email['subject'],
                        body:    $email['body'],
                        type:    'credentials',
                    );
                }

                if ($student->email && !str_contains($student->email, 'temp.')) {
                    $schoolName = $school->name ?? 'the school';
                    $body = "Hello {$student->first_name},\n\n"
                        . "Your student account has been created at {$schoolName}.\n\n"
                        . "Login Email: {$student->email}\n"
                        . "Password: {$defaultPassword}\n"
                        . "Portal: {$this->portalUrl()}\n\n"
                        . "Please change your password after your first login.\n\n"
                        . "Regards,\n{$schoolName}";

                    SendEmailJob::dispatch(
                        to:       $student->email,
                        subject:  'Your Student Login Credentials',
                        body:     $body,
                        schoolId: $school ? (string) $school->id : null,
                        type:     'credentials',
                    );
                }
            } catch (\Exception $emailException) {
                Log::warning('Student created but credential email could not be queued', [
                    'student_id' => $student->id,
                    'error'      => $emailException->getMessage(),
                ]);
            }

            return response()->json([
                'message' => 'Student created successfully',
                'student' => $student->load(['school', 'class', 'arm', 'user', 'guardians']),
                'login_credentials' => [
                    'email'    => $student->email,
                    'password' => $defaultPassword,
                    'note'     => 'Password is surname in lowercase. Student should change it on first login.',
                ]
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            report($e);
            return response()->json([
                'error' => 'Student creation failed',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    // portalUrl() and createOrFindGuardian() moved to
    // Concerns\ManagesGuardianAccounts (shared with AdmissionController's
    // approve-to-enroll flow).

    /**
     * Update student information
     */
    public function update(Request $request, int $id): JsonResponse
    {
        // Editing shares student.create — both are "can modify the roster",
        // as opposed to student.delete (permanent removal) and student.read
        // (view only). Route access is already admin-tier only
        // (school_admin/principal/vice_principal/admin), so this only adds
        // the ability to dial it down for 'admin' specifically; nothing
        // else currently reaches this method to begin with.
        // Role Access → "Edit student records" (student.update).
        if ($denied = $this->requireCapability($request, 'student.update')) {
            return $denied;
        }

        $student = Student::find($id);

        if (!$student) {
            return response()->json([
                'error' => 'Student not found'
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'first_name' => 'sometimes|string|max:255',
            'last_name' => 'sometimes|string|max:255',
            'middle_name' => 'nullable|string|max:255',
            'class_id' => 'sometimes|exists:classes,id',
            'arm_id' => 'nullable|exists:arms,id',
            'date_of_birth' => 'sometimes|date',
            'gender' => 'sometimes|in:male,female,other',
            'phone' => 'nullable|string|max:20',
            'address' => 'nullable|string|max:500',
            'blood_group' => 'nullable|string|max:10',
            'parent_name' => 'nullable|string|max:255',
            'parent_phone' => 'nullable|string|max:20',
            'parent_email' => 'nullable|email|max:255',
            'emergency_contact' => 'nullable|string|max:20',
            'status' => 'sometimes|in:active,inactive,suspended,graduated',
            'medical_info' => 'nullable|array',
            'transport_info' => 'nullable|array',
            'hostel_info' => 'nullable|array',
            'nationality'      => 'nullable|string|max:100',
            'state_of_origin'  => 'nullable|string|max:100',
            'religion'         => 'nullable|string|max:100',
            'admission_number' => ['sometimes', 'required', 'string', 'max:64', Rule::unique('students', 'admission_number')->ignore($student->id)],
            'email' => ['sometimes', 'nullable', 'email', 'max:255', Rule::unique('students', 'email')->ignore($student->id)],
            'profile_picture' => 'nullable|string|max:2048',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors()
            ], 422);
        }

        try {
            $student->update($request->only([
                'first_name', 'last_name', 'middle_name', 'class_id', 'arm_id', 'date_of_birth', 'gender',
                'phone', 'address', 'blood_group', 'parent_name', 'parent_phone', 'parent_email',
                'emergency_contact', 'status', 'medical_info', 'transport_info', 'hostel_info',
                'nationality', 'state_of_origin', 'religion',
                'admission_number', 'email', 'profile_picture',
            ]));

            // Update user account if name changed
            if ($request->has('first_name') || $request->has('last_name')) {
                $user = $student->user;
                if ($user) {
                    $user->update([
                        'name' => $student->fresh()->getFullNameAttribute()
                    ]);
                }
            }

            if ($request->filled('email') && $student->user_id) {
                User::where('id', $student->user_id)->update(['email' => $request->email]);
            }

            return response()->json([
                'message' => 'Student updated successfully',
                'student' => $student->fresh()->load(['school', 'class', 'arm', 'user'])
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Student update failed',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete student (soft delete)
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'student.delete')) {
            return $denied;
        }

        $student = Student::find($id);

        if (!$student) {
            return response()->json([
                'error' => 'Student not found'
            ], 404);
        }

        try {
            $this->deleteStudent($student);

            DashboardController::bustCache();

            return response()->json([
                'message' => 'Student deleted successfully'
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Student deletion failed',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * POST /students/bulk-delete  { ids: [] }
     */
    public function bulkDestroy(Request $request): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'student.delete')) {
            return $denied;
        }

        $validated = $request->validate([
            'ids'   => 'required|array|min:1|max:500',
            'ids.*' => 'integer',
        ]);

        $deleted = 0;
        foreach (Student::whereIn('id', $validated['ids'])->get() as $student) {
            $this->deleteStudent($student);
            $deleted++;
        }

        DashboardController::bustCache();

        return response()->json(['message' => "{$deleted} student(s) deleted", 'deleted' => $deleted]);
    }

    /**
     * POST /students/bulk-status  { ids: [], status }
     */
    public function bulkStatus(Request $request): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'student.update')) {
            return $denied;
        }

        $validated = $request->validate([
            'ids'    => 'required|array|min:1|max:500',
            'ids.*'  => 'integer',
            'status' => 'required|in:active,inactive,suspended,graduated',
        ]);

        $updated = Student::whereIn('id', $validated['ids'])->update(['status' => $validated['status']]);

        DashboardController::bustCache();

        return response()->json(['message' => 'Status updated', 'updated' => $updated]);
    }

    /**
     * Soft-deletes the student and their login account, revoking tokens.
     */
    private function deleteStudent(Student $student): void
    {
        DB::transaction(function () use ($student) {
            $user = $student->user;
            if ($user) {
                $user->tokens()->delete(); // revoke all Sanctum tokens
                $user->delete();           // sets deleted_at on users table
            }

            // Soft-delete the student record (sets deleted_at, excluded from all normal queries)
            $student->delete();
        });
    }

    /**
     * Get student attendance records
     */
    public function attendance(Request $request, int $id): JsonResponse
    {
        $student = Student::find($id);

        if (!$student) {
            return response()->json(['error' => 'Student not found'], 404);
        }

        // ── Row-level scoping ────────────────────────────────────────────────
        $user  = $request->user();
        $ownId = $this->ownStudentId($user);
        if ($ownId !== null && $ownId !== $student->id) {
            return $this->forbiddenResponse('You may only view your own attendance.');
        }
        if ($ownId === null) {
            $guardianStudentIds = $this->accessibleStudentIdsForGuardian($user);
            if ($guardianStudentIds !== null) {
                if (!in_array($student->id, $guardianStudentIds, true)) {
                    return $this->forbiddenResponse('This student is not one of your children.');
                }
                // Parents see attendance only when the school allows it (Role Access, off by default).
                if (! $this->roleCan($request, 'parent.attendance')) {
                    return $this->forbiddenResponse('The school does not share attendance with parents.');
                }
            } else {
                if (! $this->studentWithinScope($user, (int) $student->id)) {
                    return $this->forbiddenResponse('You do not have access to this student record.');
                }
            }
        }

        $query = Attendance::where('attendanceable_type', Student::class)
                           ->where('attendanceable_id', $id);

        if ($request->filled('date_from')) $query->whereDate('date', '>=', $request->date_from);
        if ($request->filled('date_to'))   $query->whereDate('date', '<=', $request->date_to);

        $records     = $query->orderBy('date')->get();
        $totalDays   = $records->count();
        $presentDays = $records->where('is_absent', false)->count();
        $absentDays  = $records->where('is_absent', true)->count();

        // Parents and students: their own figures only — the day and whether present, nothing about staff.
        $isFamily = in_array($user?->role, ['guardian', 'parent', 'student'], true);
        if ($isFamily) {
            $records = $records->map(fn ($r) => [
                'date' => $r->date instanceof \DateTimeInterface ? $r->date->format('Y-m-d') : substr((string) $r->date, 0, 10),
                'status' => $r->status ?: ($r->is_absent ? 'absent' : 'present'),
            ])->values();
        }

        return response()->json([
            'student' => [
                'id'               => $student->id,
                'name'             => $student->getFullNameAttribute(),
                'admission_number' => $student->admission_number,
            ],
            'attendance' => $records,
            'summary'    => [
                'total_days'            => $totalDays,
                'present_days'          => $presentDays,
                'absent_days'           => $absentDays,
                'attendance_percentage' => $totalDays > 0 ? round(($presentDays / $totalDays) * 100, 1) : 0,
            ],
        ]);
    }

    /**
     * Get student academic results
     */
    public function results(Request $request, int $id): JsonResponse
    {
        $student = Student::find($id);

        if (!$student) {
            return response()->json(['error' => 'Student not found'], 404);
        }

        // ── Row-level scoping ────────────────────────────────────────────────
        $user  = $request->user();
        $ownId = $this->ownStudentId($user);
        if ($ownId !== null && $ownId !== $student->id) {
            return $this->forbiddenResponse('You may only view your own results.');
        }
        if ($ownId === null) {
            if (! $this->studentWithinScope($user, (int) $student->id)) {
                return $this->forbiddenResponse('You do not have access to this student record.');
            }
        }

        $query = Result::where('student_id', $id)->with(['subject', 'exam']);

        if ($request->filled('exam_id')) $query->where('exam_id', $request->exam_id);

        $results      = $query->get();
        $totalSubjects = $results->count();
        $avgScore      = $totalSubjects > 0 ? round($results->avg('score'), 1) : 0;

        return response()->json([
            'student' => [
                'id'               => $student->id,
                'name'             => $student->getFullNameAttribute(),
                'admission_number' => $student->admission_number,
            ],
            'results' => $results,
            'summary' => [
                'total_subjects' => $totalSubjects,
                'average_score'  => $avgScore,
                'overall_grade'  => $this->calculateGrade((float) $avgScore),
            ],
        ]);
    }

    /**
     * Get student assignments
     */
    public function assignments(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $ownId = $this->ownStudentId($user);
        if ($ownId !== null && $ownId !== $id) {
            return $this->forbiddenResponse('You can only view your own assignments.');
        }
        $guardianIds = $this->accessibleStudentIdsForGuardian($user);
        if ($guardianIds !== null && ! in_array($id, $guardianIds, true)) {
            return $this->forbiddenResponse('This student is not one of your children.');
        }

        $student = Student::find($id);

        if (!$student) {
            return response()->json([
                'error' => 'Student not found'
            ], 404);
        }

        // Get assignments through student's class, with this student's own submission (if any)
        $assignments = \App\Models\Assignment::where('class_id', $student->class_id)
            ->with(['subject', 'teacher', 'submissions' => function ($query) use ($student) {
                $query->where('student_id', $student->id);
            }])
            ->get()
            ->map(function (\App\Models\Assignment $assignment) {
                $submission = $assignment->submissions->first();

                return [
                    'id' => $assignment->id,
                    'title' => $assignment->title,
                    'description' => $assignment->description,
                    'subject_name' => $assignment->subject?->name,
                    'teacher_name' => $assignment->teacher?->getFullNameAttribute(),
                    'due_date' => $assignment->due_date,
                    'total_marks' => $assignment->total_marks,
                    'status' => $submission?->status ?? 'pending',
                    'marks_obtained' => $submission?->marks_obtained,
                    'submitted_at' => $submission?->submitted_at,
                    'is_late' => $submission?->is_late,
                    'feedback' => $submission?->feedback,
                ];
            });

        return response()->json([
            'student' => [
                'id' => $student->id,
                'name' => $student->getFullNameAttribute(),
            ],
            'assignments' => $assignments,
            'data' => $assignments,
        ]);
    }

    /**
     * Get subjects the student is enrolled in (via student_subjects pivot).
     */
    public function subjects(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if ($user && $user->role === 'student' && $this->ownStudentId($user) !== $id) {
            return $this->forbiddenResponse('You can only view your own subjects.');
        }
        $guardianIds = $this->accessibleStudentIdsForGuardian($user);
        if ($guardianIds !== null && ! in_array($id, $guardianIds, true)) {
            return $this->forbiddenResponse('This student is not one of your children.');
        }

        $student = Student::with(['class:id,name', 'arm:id,name'])->find($id);

        if (! $student) {
            return response()->json(['error' => 'Student not found'], 404);
        }

        $subjects = $student->subjects()
            ->with([
                'department:id,name',
                'teacher:id,first_name,last_name',
                'class:id,name,level',
            ])
            ->withPivot('status', 'grade', 'remarks')
            ->orderBy('name')
            ->get();

        if ($subjects->isEmpty()) {
            $subjects = \App\Models\Subject::query()
                ->where('class_id', $student->class_id)
                ->with(['department:id,name', 'teacher:id,first_name,last_name', 'class:id,name,level'])
                ->orderBy('name')
                ->get();
        }

        $subjects = $subjects->map(function ($s) use ($student) {
                return [
                    'id'          => $s->id,
                    'name'        => $s->name,
                    'code'        => $s->code,
                    'description' => $s->description,
                    'credits'     => $s->credits,
                    'credit_units'=> $s->credits,
                    'department'  => $s->department?->name,
                    'teacher'     => $s->teacher
                        ? trim("{$s->teacher->first_name} {$s->teacher->last_name}")
                        : null,
                    'teacher_name' => $s->teacher
                        ? trim("{$s->teacher->first_name} {$s->teacher->last_name}")
                        : null,
                    'class'       => $s->class?->name ?? $student->class?->name,
                    'class_name'  => $s->class?->name ?? $student->class?->name,
                    'arm_name'    => $student->arm?->name,
                    'enrollment'  => isset($s->pivot) ? [
                        'status'  => $s->pivot->status ?? 'active',
                        'grade'   => $s->pivot->grade ?? null,
                        'remarks' => $s->pivot->remarks ?? null,
                    ] : ['status' => 'active', 'grade' => null, 'remarks' => null],
                ];
            });

        return response()->json([
            'student'  => [
                'id'    => $student->id,
                'name'  => $student->getFullNameAttribute(),
                'class' => $student->class?->name,
                'arm'   => $student->arm?->name,
            ],
            'subjects' => $subjects,
            'data'     => $subjects,
            'total'    => $subjects->count(),
        ]);
    }

    /**
     * Generate admission number for a student
     */
    public function generateAdmissionNumber(Request $request): JsonResponse
    {
        // Compasse does not make up admission numbers: the school enters the one in its admission register.
        return response()->json(['error' => "Enter the student's admission number from your admission register — Compasse does not create one."], 422);

        $validator = Validator::make($request->all(), [
            'class_id' => 'nullable|exists:classes,id'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors()
            ], 422);
        }

        try {
            // Auto-get school_id from tenant context
            $schoolId = $this->getSchoolIdFromTenant($request);
            if (!$schoolId) {
                return response()->json([
                    'error' => 'School not found',
                    'message' => 'Unable to determine school from tenant context'
                ], 400);
            }

            $admissionNumber = Student::generateAdmissionNumber(
                $schoolId,
                $request->class_id
            );

            return response()->json([
                'admission_number' => $admissionNumber
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Admission number generation failed',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Generate email and username for a student
     */
    public function generateCredentials(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors()
            ], 422);
        }

        try {
            // Auto-get school_id from tenant context
            $schoolId = $this->getSchoolIdFromTenant($request);
            if (!$schoolId) {
                return response()->json([
                    'error' => 'School not found',
                    'message' => 'Unable to determine school from tenant context'
                ], 400);
            }

            $email = Student::generateStudentEmail(
                $request->first_name,
                $request->last_name,
                $schoolId
            );

            $username = Student::generateStudentUsername(
                $request->first_name,
                $request->last_name
            );

            return response()->json([
                'email' => $email,
                'username' => $username
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Credential generation failed',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Calculate grade based on score
     */
    private function calculateGrade(float $score): string
    {
        if ($score >= 90) return 'A+';
        if ($score >= 80) return 'A';
        if ($score >= 70) return 'B';
        if ($score >= 60) return 'C';
        if ($score >= 50) return 'D';
        return 'F';
    }

    /**
     * Calculate class position
     */
    private function calculateClassPosition(Student $student, $results): int
    {
        // This would need to be implemented based on your grading system
        // For now, return a placeholder
        return 1;
    }
}
