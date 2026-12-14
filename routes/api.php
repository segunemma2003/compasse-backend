<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use App\Http\Controllers\TenantController;
use App\Http\Controllers\SchoolController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DropdownController;
use App\Http\Controllers\StudentController;
use App\Http\Controllers\TeacherController;
use App\Http\Controllers\ClassController;
use App\Http\Controllers\ClassLevelController;
use App\Http\Controllers\SubjectController;
use App\Http\Controllers\ArmController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\AcademicYearController;
use App\Http\Controllers\TermController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\EmailLogController;
use App\Http\Controllers\JobMonitorController;
use App\Http\Controllers\FileUploadController;
use App\Http\Controllers\GuardianController;
use App\Http\Controllers\CBTController;
use App\Http\Controllers\ExamController;
use App\Http\Controllers\AssignmentController;
use App\Http\Controllers\ResultController;
use App\Http\Controllers\LivestreamController;
use App\Http\Controllers\SchoolMeetingController;
use App\Http\Controllers\OnlineFeePaymentController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\SMSController;
use App\Http\Controllers\EmailController;
use App\Http\Controllers\FeeController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\TransportRouteController;
use App\Http\Controllers\VehicleController;
use App\Http\Controllers\DriverController;
use App\Http\Controllers\SecurePickupController;
use App\Http\Controllers\HostelRoomController;
use App\Http\Controllers\HostelAllocationController;
use App\Http\Controllers\HostelMaintenanceController;
use App\Http\Controllers\HealthRecordController;
use App\Http\Controllers\HealthAppointmentController;
use App\Http\Controllers\MedicationController;
use App\Http\Controllers\InventoryItemController;
use App\Http\Controllers\InventoryCategoryController;
use App\Http\Controllers\InventoryTransactionController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\BulkController;
use App\Http\Controllers\QuestionController;
use App\Http\Controllers\QuestionBankController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\QuizController;
use App\Http\Controllers\GradeController;
use App\Http\Controllers\TimetableController;
use App\Http\Controllers\TimetablePeriodController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\StoryController;
use App\Http\Controllers\LibraryController;
use App\Http\Controllers\HouseController;
use App\Http\Controllers\SportController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\AchievementController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\RoleCapabilityController;
use App\Http\Controllers\LandingPageController;
use App\Http\Controllers\AdmissionController;
use App\Http\Controllers\PublicAdmissionController;
use App\Http\Controllers\RecruitmentController;
use App\Http\Controllers\PublicRecruitmentController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\GradingSystemController;
use App\Http\Controllers\ContinuousAssessmentController;
use App\Http\Controllers\PsychomotorAssessmentController;
use App\Http\Controllers\ScoreboardController;
use App\Http\Controllers\PromotionController;
use App\Http\Controllers\ReportCardController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\ExamSubmissionController;
use App\Http\Controllers\BroadsheetController;
use App\Http\Controllers\CheckpointReportController;
use App\Http\Controllers\TeacherPeriodicReportController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

// CI deploy webhook — HTTPS trigger from GitHub Actions (no inbound SSH needed)
Route::prefix('v1')->group(function () {
    Route::post('internal/deploy', [\App\Http\Controllers\DeployWebhookController::class, 'trigger'])
        ->middleware('throttle:10,1');
    Route::get('internal/deploy/status', [\App\Http\Controllers\DeployWebhookController::class, 'status'])
        ->middleware('throttle:30,1');

    Route::post('webhooks/mux', [\App\Http\Controllers\MuxWebhookController::class, 'handle'])
        ->middleware('throttle:120,1');

    // Google OAuth comes back here (one fixed URL for every school; the state says which).
    Route::get('integrations/google/callback', [\App\Http\Controllers\GoogleIntegrationController::class, 'callback'])
        ->middleware('throttle:30,1');
});

// Health check routes (accessible at /api/health and /api/v1/health)
Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'timestamp' => now(),
        'version' => '1.0.0'
    ]);
});
Route::prefix('v1')->get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'timestamp' => now(),
        'version' => '1.0.0'
    ]);
}); 
Route::prefix('v1')->group(function () {
    Route::get('/health', function () {
        return response()->json(['status' => 'ok', 'timestamp' => now(), 'version' => '1.0.0']);
    });
});

// Database diagnostic route — super admin only, never public
Route::get('/health/db', function () {
    try {
        $pdo = DB::connection('mysql')->getPdo();
        return response()->json([
            'connection_status' => 'success',
            'server_version'    => $pdo->getAttribute(PDO::ATTR_SERVER_VERSION),
        ]);
    } catch (\Exception $e) {
        return response()->json([
            'connection_status' => 'failed',
            'error_code'        => $e->getCode(),
        ], 500);
    }
})->middleware(['auth:sanctum', 'role:super_admin']);

// Public routes (no tenant required)
Route::prefix('v1')->group(function () {
    // Public school lookup by subdomain/tenant name (no auth required)
    Route::get('schools/by-subdomain/{subdomain}', [SchoolController::class, 'getByUrlSubdomain']);
    Route::get('schools/by-subdomain', [SchoolController::class, 'getByUrlSubdomain']);
    Route::get('schools/subdomain/{subdomain}', [SchoolController::class, 'getBySubdomain']);

    // Public landing page endpoints (no auth)
    Route::get('schools/landing-page/templates', [LandingPageController::class, 'getTemplates']);
    Route::get('public/{subdomain}', [LandingPageController::class, 'publicLandingPage']);

    // Tenant public-disk files (profile pictures, signatures, digital library
    // items, ...) — see TenantFileController for why this can't just be the
    // /storage symlink. No auth: these are the same files an <img>/<a> tag
    // would load from a public disk anyway. {path} may contain slashes.
    Route::get('files/{subdomain}/{path}', [\App\Http\Controllers\TenantFileController::class, 'show'])
        ->where('path', '.*')
        ->name('tenant.file.show');
    // Same files with the path in the query string: the web server sends any URL ending
    // in .jpg/.png/… to its static-file rule (404), so picture links use this form.
    Route::get('media/{subdomain}', [\App\Http\Controllers\TenantFileController::class, 'media'])
        ->name('tenant.media.show');

    // Public admissions: registration form + entrance exam (no auth)
    Route::get('public/{subdomain}/admissions/cycles',              [PublicAdmissionController::class, 'openCycles']);
    Route::post('public/{subdomain}/admissions/apply',              [PublicAdmissionController::class, 'apply']);
    Route::get('public/{subdomain}/admissions/status/{token}',      [PublicAdmissionController::class, 'status']);
    Route::post('public/{subdomain}/admissions/exam/{token}/start', [PublicAdmissionController::class, 'startExam']);
    Route::post('public/{subdomain}/admissions/exam/{token}/submit',[PublicAdmissionController::class, 'submitExam']);

    // Public careers page: job openings + applications (no auth)
    Route::get('public/{subdomain}/careers/jobs',          [PublicRecruitmentController::class, 'openJobs']);
    Route::post('public/{subdomain}/careers/apply',         [PublicRecruitmentController::class, 'apply']);
    Route::get('public/{subdomain}/careers/status/{token}', [PublicRecruitmentController::class, 'status']);

    // Public tenant verification (no auth required)
    Route::post('tenants/verify', [TenantController::class, 'verify']);
    Route::get('tenants/verify', [TenantController::class, 'verify']);

    // Super Admin only routes (no tenant required)
    Route::middleware(['auth:sanctum', 'role:super_admin'])->group(function () {
        // Tenant management
        Route::apiResource('tenants', TenantController::class);
        Route::get('tenants/{tenant}/stats',            [TenantController::class, 'stats']);
        Route::get('tenants/{tenant}/provision-status', [TenantController::class, 'provisionStatus']);
        Route::post('tenants/{tenant}/reprovision',     [TenantController::class, 'reprovision']);
        Route::post('tenants/{tenant}/run-migrations',  [TenantController::class, 'runMigrations']);
        Route::post('tenants/{tenant}/sync-school',      [TenantController::class, 'syncSchool']);
        Route::post('tenants/{tenant}/seed-school',      [TenantController::class, 'seedSchool']);
        Route::post('tenants/{tenant}/open',             [\App\Http\Controllers\SuperAdminSchoolAccessController::class, 'open']);
        Route::post('tenants/{tenant}/resend-welcome',   [TenantController::class, 'resendWelcome']);
        Route::post('tenants/{tenant}/send-mail',        [TenantController::class, 'sendMail']);

        // School management (create, delete, list all) - SuperAdmin specific paths
        Route::post('schools', [SchoolController::class, 'store']);
        Route::get('schools', [SchoolController::class, 'index']);
        Route::get('admin/schools/{school}', [SchoolController::class, 'show']); // SuperAdmin: GET school details
        Route::put('admin/schools/{school}', [SchoolController::class, 'update']); // SuperAdmin: UPDATE school
        Route::get('admin/schools/{school}/stats', [SchoolController::class, 'stats']); // SuperAdmin: GET school stats
        Route::get('admin/schools/{school}/dashboard', [SchoolController::class, 'dashboard']); // SuperAdmin: GET school dashboard
        Route::delete('schools/{school}', [SchoolController::class, 'destroy']);

        // School management actions (SuperAdmin specific)
        Route::post('admin/schools/{school}/suspend', [SchoolController::class, 'suspend']);
        Route::post('admin/schools/{school}/activate', [SchoolController::class, 'activate']);
        Route::post('admin/schools/{school}/send-email', [SchoolController::class, 'sendEmail']);
        Route::post('admin/schools/{school}/reset-admin-password', [SchoolController::class, 'resetAdminPassword']);
        Route::get('admin/schools/{school}/users-count', [SchoolController::class, 'usersCount']);
        Route::get('admin/schools/{school}/activity-logs', [SchoolController::class, 'activityLogs']);
        Route::get('admin/schools/{school}/modules', [SchoolController::class, 'getModules']);
        Route::put('admin/schools/{school}/modules', [SchoolController::class, 'updateModules']);
        Route::get('admin/schools/{school}/sms-units',  [\App\Http\Controllers\SmsUnitsAdminController::class, 'show']);
        Route::post('admin/schools/{school}/sms-units', [\App\Http\Controllers\SmsUnitsAdminController::class, 'give']);
        Route::put('admin/schools/{school}/sms-units',  [\App\Http\Controllers\SmsUnitsAdminController::class, 'limit']);

        // Super Admin: manage signatures for any school
        Route::get('admin/schools/{schoolId}/signatures',                    [\App\Http\Controllers\SchoolSignatureController::class, 'index']);
        Route::post('admin/schools/{schoolId}/signatures',                   [\App\Http\Controllers\SchoolSignatureController::class, 'upsert']);
        Route::delete('admin/schools/{schoolId}/signatures/{signatureId}',   [\App\Http\Controllers\SchoolSignatureController::class, 'delete']);

        // Super Admin Dashboard
        Route::get('dashboard/super-admin', [DashboardController::class, 'superAdmin']);

        // Super Admin change-password (no tenant context needed)
        Route::post('auth/change-password', [AuthController::class, 'changePassword']);

        // Super Admin Subscription Management
        Route::get('admin/subscriptions', [SubscriptionController::class, 'adminIndex']);
        Route::post('admin/schools/{school}/subscriptions', [SubscriptionController::class, 'adminCreate']);
        Route::put('admin/subscriptions/{subscription}', [SubscriptionController::class, 'adminUpdate']);
        Route::post('admin/subscriptions/{subscription}/cancel', [SubscriptionController::class, 'adminCancel']);
        Route::post('admin/subscriptions/{subscription}/extend', [SubscriptionController::class, 'adminExtend']);
        Route::get('admin/plans', [SubscriptionController::class, 'getPlans']);

        // Email logs
        Route::get('admin/email-logs', [EmailLogController::class, 'index']);

        // Job / queue monitoring
        Route::get('admin/jobs/stats',                [JobMonitorController::class, 'stats']);
        Route::get('admin/jobs/pending',              [JobMonitorController::class, 'pendingJobs']);
        Route::get('admin/jobs/completed',            [JobMonitorController::class, 'completedJobs']);
        Route::get('admin/jobs/failed',               [JobMonitorController::class, 'failedJobs']);
        Route::post('admin/jobs/failed/retry-all',    [JobMonitorController::class, 'retryAll']);
        Route::get('admin/platform-settings',            [\App\Http\Controllers\PlatformSettingsController::class, 'show']);
        Route::put('admin/platform-settings',            [\App\Http\Controllers\PlatformSettingsController::class, 'update']);
        Route::post('admin/platform-settings/test-sms',  [\App\Http\Controllers\PlatformSettingsController::class, 'testSms']);
        Route::post('admin/platform-settings/test-whatsapp', [\App\Http\Controllers\PlatformSettingsController::class, 'testWhatsapp']);
        Route::get('admin/tenants/{tenant}/messaging',   [\App\Http\Controllers\PlatformSettingsController::class, 'tenantMessaging']);
        Route::put('admin/tenants/{tenant}/messaging',   [\App\Http\Controllers\PlatformSettingsController::class, 'updateTenantMessaging']);
        Route::delete('admin/jobs/failed',            [JobMonitorController::class, 'clearFailed']);
        Route::post('admin/jobs/failed/{uuid}/retry', [JobMonitorController::class, 'retryJob']);
        Route::delete('admin/jobs/failed/{uuid}',     [JobMonitorController::class, 'deleteJob']);
        Route::get('admin/scheduler-logs',            [JobMonitorController::class, 'schedulerLogs']);

        // Expiring subscriptions (active, ending within 7 days)
        Route::get('admin/subscriptions/expiring', function () {
            $subs = \App\Models\Subscription::with(['school', 'plan'])
                ->where('status', 'active')
                ->where('end_date', '>', now())
                ->where('end_date', '<=', now()->addDays(7)->endOfDay())
                ->orderBy('end_date')
                ->get()
                ->map(fn ($s) => [
                    'id'          => $s->id,
                    'school_id'   => $s->school_id,
                    'school_name' => $s->school?->name,
                    'plan'        => $s->plan?->name,
                    'end_date'    => $s->end_date,
                    'days_left'   => (int) now()->diffInDays($s->end_date, false),
                ]);

            return response()->json(['subscriptions' => $subs]);
        });

        // Super Admin Plan CRUD
        Route::get('plans/all', [PlanController::class, 'index']);
        Route::post('plans', [PlanController::class, 'store']);
        Route::get('plans/{plan}', [PlanController::class, 'show']);
        Route::put('plans/{plan}', [PlanController::class, 'update']);
        Route::delete('plans/{plan}', [PlanController::class, 'destroy']);

        // ── Central Question Bank (Super Admin) ──────────────��────────────
        Route::prefix('admin/question-bank')->group(function () {
            // Overview stats
            Route::get('stats', [\App\Http\Controllers\SuperAdminQuestionBankController::class, 'stats']);

            // Subjects
            Route::get('subjects',          [\App\Http\Controllers\SuperAdminQuestionBankController::class, 'subjectIndex']);
            Route::post('subjects',         [\App\Http\Controllers\SuperAdminQuestionBankController::class, 'subjectStore']);
            Route::put('subjects/{id}',     [\App\Http\Controllers\SuperAdminQuestionBankController::class, 'subjectUpdate']);
            Route::delete('subjects/{id}',  [\App\Http\Controllers\SuperAdminQuestionBankController::class, 'subjectDestroy']);

            // Questions
            Route::get('questions',             [\App\Http\Controllers\SuperAdminQuestionBankController::class, 'questionIndex']);
            Route::post('questions',            [\App\Http\Controllers\SuperAdminQuestionBankController::class, 'questionStore']);
            Route::post('questions/bulk',       [\App\Http\Controllers\SuperAdminQuestionBankController::class, 'questionBulkStore']);
            Route::get('questions/{id}',        [\App\Http\Controllers\SuperAdminQuestionBankController::class, 'questionShow']);
            Route::put('questions/{id}',        [\App\Http\Controllers\SuperAdminQuestionBankController::class, 'questionUpdate']);
            Route::delete('questions/{id}',     [\App\Http\Controllers\SuperAdminQuestionBankController::class, 'questionDestroy']);

            // School subscriptions to the bank
            Route::get('aloc',                  [\App\Http\Controllers\SuperAdminQuestionBankController::class, 'alocInfo']);
            Route::post('import-aloc',          [\App\Http\Controllers\SuperAdminQuestionBankController::class, 'importAloc']);
            Route::get('subscriptions',         [\App\Http\Controllers\SuperAdminQuestionBankController::class, 'subscriptionIndex']);
            Route::post('subscriptions',        [\App\Http\Controllers\SuperAdminQuestionBankController::class, 'subscriptionStore']);
            Route::put('subscriptions/{id}',    [\App\Http\Controllers\SuperAdminQuestionBankController::class, 'subscriptionUpdate']);
            Route::delete('subscriptions/{id}', [\App\Http\Controllers\SuperAdminQuestionBankController::class, 'subscriptionDestroy']);
        });
    });

    // Authentication routes
    Route::prefix('auth')->group(function () {
        // Rate-limited unauthenticated endpoints: max 5 attempts per minute per IP
        Route::middleware(['throttle:5,1'])->group(function () {
            Route::post('login', [AuthController::class, 'login']);
            Route::post('register', [AuthController::class, 'register']);
            Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
            Route::post('reset-password', [AuthController::class, 'resetPassword']);
        });

        Route::post('logout', [AuthController::class, 'logout'])->middleware(['auth:sanctum']);
        Route::post('refresh', [AuthController::class, 'refresh'])->middleware(['auth:sanctum']);
        Route::post('refresh-token', [AuthController::class, 'refresh'])->middleware(['auth:sanctum']);
    });

    // =========================================================================
    // TENANT ROUTES
    // tenant middleware switches the DB connection before Sanctum authenticates,
    // so tokens are always looked up in the right database.
    //
    // Role groups (innermost wins for write routes):
    //   $admin  = school_admin, principal, vice_principal, admin
    //   $staff  = $admin + teacher, class_teacher, subject_teacher, year_tutor, hod
    //   $finance= school_admin, principal, accountant, admin
    // =========================================================================
    // Fee payments settle through PayHub now (see OnlineFeePaymentController),
    // which receives its own Paystack/Flutterwave webhooks on PayHub's own
    // account — Compasse no longer gets a direct provider webhook for fees.
    // Subscription billing is unrelated and still goes straight to Paystack.
    Route::middleware(['tenant'])->post('subscriptions/payments/webhook/paystack', [SubscriptionController::class, 'paystackWebhook']);
    // Clock in / out with a PIN or card after scanning the school's QR code (or at the gate kiosk) — no sign-in.
    Route::middleware(['tenant', 'throttle:60,1'])->post('attendance/pin-clock', [\App\Http\Controllers\StaffAttendanceController::class, 'pinClock']);
    // Fingerprint / face clock-in with a passkey on the person's own phone (no sign-in, like the PIN).
    Route::middleware(['tenant', 'throttle:60,1'])->post('attendance/passkey-clock/options', [\App\Http\Controllers\StaffAttendanceController::class, 'passkeyClockOptions']);
    Route::middleware(['tenant', 'throttle:60,1'])->post('attendance/passkey-clock', [\App\Http\Controllers\StaffAttendanceController::class, 'passkeyClock']);

    Route::middleware(['tenant', 'auth:sanctum'])->group(function () {

        // ── Auth ─────────────────────────────────────────────────────────────
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::post('auth/change-password', [AuthController::class, 'changePassword']);

        // ── Universal (every authenticated tenant user) ───────────────────
        Route::get('roles', [UserController::class, 'getRoles']);
        // Aggregate counts only (no financial/PII data) — safe for everyone.
        Route::get('dashboard/stats', [DashboardController::class, 'getStats']);

        // Each role-specific dashboard exposes data (revenue, fee defaulters,
        // health/security logs, etc.) that only makes sense for that role
        // (plus school leadership, who may view any dashboard). Previously
        // this whole group had no role gate at all — any authenticated user,
        // including students/guardians, could hit /dashboard/accountant and
        // see named fee defaulters, or /dashboard/admin for revenue totals.
        Route::middleware(['role:school_admin,principal,vice_principal,admin'])->group(function () {
            Route::get('dashboard',              [DashboardController::class, 'admin']);
            Route::get('dashboard/admin',        [DashboardController::class, 'admin']);
            Route::get('dashboard/finance',      [DashboardController::class, 'finance']);
        });
        Route::prefix('dashboard')->group(function () {
            Route::middleware(['role:teacher,class_teacher,subject_teacher,year_tutor,hod,school_admin,principal,vice_principal,admin'])->group(function () {
                Route::get('teacher', [DashboardController::class, 'teacher']);
                Route::get('hod',     [DashboardController::class, 'hod']);
            });
            Route::middleware(['role:student'])->group(function () {
                Route::get('student', [DashboardController::class, 'student']);
            });
            Route::middleware(['role:parent,guardian'])->group(function () {
                Route::get('parent', [DashboardController::class, 'parent']);
            });
            Route::middleware(['role:accountant,school_admin,principal,vice_principal,admin'])->group(function () {
                Route::get('accountant', [DashboardController::class, 'accountant']);
            });
            Route::middleware(['role:librarian,school_admin,principal,vice_principal,admin'])->group(function () {
                Route::get('librarian', [DashboardController::class, 'librarian']);
            });
            Route::middleware(['role:driver,school_admin,principal,vice_principal,admin'])->group(function () {
                Route::get('driver', [DashboardController::class, 'driver']);
            });
            Route::middleware(['role:principal,school_admin,vice_principal,admin'])->group(function () {
                Route::get('principal', [DashboardController::class, 'principal']);
            });
            Route::middleware(['role:vice_principal,school_admin,principal,admin'])->group(function () {
                Route::get('vice-principal', [DashboardController::class, 'vicePrincipal']);
            });
            Route::middleware(['role:nurse,school_admin,principal,vice_principal,admin'])->group(function () {
                Route::get('nurse', [DashboardController::class, 'nurse']);
            });
            Route::middleware(['role:security,school_admin,principal,vice_principal,admin'])->group(function () {
                Route::get('security', [DashboardController::class, 'security']);
            });
            Route::middleware(['role:staff,school_admin,principal,vice_principal,admin,care_assistant,sen_facilitator,sen_therapist,counsellor'])->group(function () {
                Route::get('staff', [DashboardController::class, 'staff']);
            });
            Route::middleware(['role:housemaster,school_admin,principal,vice_principal,admin'])->group(function () {
                Route::get('housemaster', [DashboardController::class, 'housemaster']);
            });
        });

        // School read (everyone)
        Route::get('schools/me',               [SchoolController::class, 'getMySchool']);

        // Self-service: a teacher's own signature for report cards. Must be
        // registered before the admin apiResource below — its wildcard
        // signatures/{signature} route would otherwise swallow "mine" as an
        // id (Laravel matches routes in registration order), and that
        // resource is admin-only anyway while any teacher may set their own.
        Route::middleware(['role:school_admin,principal,vice_principal,admin,teacher,class_teacher,subject_teacher,year_tutor,hod'])->group(function () {
            Route::get('signatures/mine',    [\App\Http\Controllers\SignatureController::class, 'showMine']);
            Route::post('signatures/mine',   [\App\Http\Controllers\SignatureController::class, 'storeMine']);
            Route::delete('signatures/mine', [\App\Http\Controllers\SignatureController::class, 'destroyMine']);
        });

        // Must be registered before schools/{school} or "landing-page" is treated as a route-model key.
        Route::middleware(['role:school_admin,principal,vice_principal,admin'])->group(function () {
            Route::get('schools/landing-page',               [LandingPageController::class, 'show']);
            Route::put('schools/landing-page',               [LandingPageController::class, 'update']);
            Route::post('schools/landing-page/upload-asset', [LandingPageController::class, 'uploadAsset']);

            // ── Digital Signatures ─────────────────────────────────────────────
            Route::get('signatures/active', [\App\Http\Controllers\SignatureController::class, 'active']);
            Route::apiResource('signatures', \App\Http\Controllers\SignatureController::class)
                ->except(['show']);
        });

        Route::get('schools/{school}',          [SchoolController::class, 'show']);
        Route::get('schools/{school}/stats',    [SchoolController::class, 'stats']);
        Route::get('schools/{school}/dashboard',[SchoolController::class, 'dashboard']);
        Route::get('schools/{school}/organogram',[SchoolController::class, 'organogram']);

        // Own profile picture
        Route::post('users/me/profile-picture',   [UserController::class, 'uploadProfilePicture']);
        Route::delete('users/me/profile-picture', [UserController::class, 'deleteProfilePicture']);
        // My Profile: staff and parents update their own personal details
        Route::get('users/me/profile', [\App\Http\Controllers\MyProfileController::class, 'show']);
        Route::put('users/me/profile', [\App\Http\Controllers\MyProfileController::class, 'update']);

        // Subscription read (everyone)
        Route::prefix('subscriptions')->group(function () {
            Route::get('/',                         [SubscriptionController::class, 'index']);
            Route::get('plans',                     [SubscriptionController::class, 'getPlans']);
            Route::get('modules',                   [SubscriptionController::class, 'getModules']);
            Route::get('status',                    [SubscriptionController::class, 'getSubscriptionStatus']);
            Route::get('{id}',                      [SubscriptionController::class, 'show']);
            Route::get('modules/{module}/access',   [SubscriptionController::class, 'checkModuleAccess']);
            Route::get('features/{feature}/access', [SubscriptionController::class, 'checkFeatureAccess']);
            Route::get('school/modules',            [SubscriptionController::class, 'getSchoolModules']);
            Route::get('school/limits',             [SubscriptionController::class, 'getSchoolLimits']);
        });

        // File uploads (everyone)
        Route::prefix('uploads')->group(function () {
            Route::get('presigned-urls',       [FileUploadController::class, 'getPresignedUrls']);
            Route::post('upload',              [FileUploadController::class, 'uploadFile']);
            Route::post('upload/multiple',     [FileUploadController::class, 'uploadMultipleFiles']);
            Route::delete('{key}',             [FileUploadController::class, 'deleteFile']);
        });

        // Communication (everyone)
        Route::prefix('communication')->group(function () {
            Route::get('messages/contacts', [MessageController::class, 'contacts']);
            Route::get('chats',             [MessageController::class, 'chats']);
            Route::get('chats/{userId}',    [MessageController::class, 'thread'])->whereNumber('userId');
            Route::post('messages/remind-teacher', [MessageController::class, 'remindTeacher']);
            Route::apiResource('messages', MessageController::class);
            Route::put('messages/{id}/read',          [MessageController::class, 'markAsRead']);
            Route::apiResource('notifications', NotificationController::class);
            Route::put('notifications/{id}/read',     [NotificationController::class, 'markAsRead']);
            Route::put('notifications/read-all',      [NotificationController::class, 'markAllAsRead']);
        });
        Route::middleware(['role:school_admin,principal,vice_principal,admin,teacher,class_teacher,subject_teacher,year_tutor,hod,accountant,staff', 'module:sms_integration'])->group(function () {
            Route::post('communication/sms/send',  [SMSController::class, 'send']);
            Route::post('communication/sms/bulk',  [SMSController::class, 'bulkSend']);
            Route::get('communication/sms/logs',   [SMSController::class, 'logs']);
            Route::get('communication/sms/status', [SMSController::class, 'status']);
        });
        Route::middleware(['role:school_admin,principal,vice_principal,admin,teacher,class_teacher,subject_teacher,year_tutor,hod,accountant,staff', 'module:email_integration'])->group(function () {
            Route::post('communication/email/send',  [EmailController::class, 'send']);
            Route::post('communication/email/bulk',  [EmailController::class, 'bulkSend']);
            Route::get('communication/email/logs',   [EmailController::class, 'logs']);
        });

        // Settings read (everyone)
        Route::get('settings',        [SettingController::class, 'index']);
        Route::get('settings/school', [SettingController::class, 'getSchoolSettings']);

        // Announcements read (everyone)
        Route::get('announcements',               [AnnouncementController::class, 'index']);
        Route::get('announcements/{announcement}', [AnnouncementController::class, 'show']);

        // Timetable read (students, teachers, staff)
        Route::get('timetable/periods',              [TimetablePeriodController::class, 'index']);
        Route::get('timetable/reminder-settings',   [TimetablePeriodController::class, 'reminderSettings']);
        Route::get('timetable/me/student',          [TimetableController::class, 'studentMe']);
        Route::get('timetable/me/teacher',          [TimetableController::class, 'teacherMe']);
        Route::get('timetable',                      [TimetableController::class, 'index']);
        Route::get('timetable/class/{class_id}',     [TimetableController::class, 'getClassTimetable']);
        Route::get('timetable/teacher/{teacher_id}', [TimetableController::class, 'getTeacherTimetable']);

        // The school's colour, for documents printed from the portal.
        Route::get('school-color', fn () => response()->json(['color' => \App\Support\SchoolColor::primary()]));
        // My Notes (each user's own notes; students mainly)
        Route::get('my-notes',            [\App\Http\Controllers\StudentNoteController::class, 'index']);
        Route::post('my-notes',           [\App\Http\Controllers\StudentNoteController::class, 'store']);
        Route::put('my-notes/{id}',       [\App\Http\Controllers\StudentNoteController::class, 'update'])->whereNumber('id');
        Route::delete('my-notes/{id}',    [\App\Http\Controllers\StudentNoteController::class, 'destroy'])->whereNumber('id');

        // Lesson notes (teachers write / draft with the school's AI key; head / HOD vets) and the school's AI key
        Route::get('lesson-notes',                 [\App\Http\Controllers\LessonNoteController::class, 'index']);
        Route::post('lesson-notes',                [\App\Http\Controllers\LessonNoteController::class, 'store']);
        Route::post('lesson-notes/generate',       [\App\Http\Controllers\LessonNoteController::class, 'generate']);
        Route::get('lesson-notes/reviewers',       [\App\Http\Controllers\LessonNoteController::class, 'reviewers']);
        Route::get('lesson-notes/shared',          [\App\Http\Controllers\LessonNoteController::class, 'shared']);
        Route::get('lesson-notes/line-managers',   [\App\Http\Controllers\LessonNoteController::class, 'lineManagers']);
        Route::put('lesson-notes/line-managers',   [\App\Http\Controllers\LessonNoteController::class, 'setLineManager']);
        Route::post('lesson-notes/{id}/share',     [\App\Http\Controllers\LessonNoteController::class, 'share'])->whereNumber('id');
        Route::get('lesson-notes/{id}',            [\App\Http\Controllers\LessonNoteController::class, 'show'])->whereNumber('id');
        Route::put('lesson-notes/{id}',            [\App\Http\Controllers\LessonNoteController::class, 'update'])->whereNumber('id');
        Route::delete('lesson-notes/{id}',         [\App\Http\Controllers\LessonNoteController::class, 'destroy'])->whereNumber('id');
        Route::post('lesson-notes/{id}/submit',    [\App\Http\Controllers\LessonNoteController::class, 'submit'])->whereNumber('id');
        Route::post('lesson-notes/{id}/review',    [\App\Http\Controllers\LessonNoteController::class, 'review'])->whereNumber('id');
        Route::get('lesson-notes/{id}/print',      [\App\Http\Controllers\LessonNoteController::class, 'print'])->whereNumber('id');
        Route::get('integrations/google',          [\App\Http\Controllers\GoogleIntegrationController::class, 'status']);
        Route::get('integrations/google/connect',  [\App\Http\Controllers\GoogleIntegrationController::class, 'connect']);
        Route::delete('integrations/google',       [\App\Http\Controllers\GoogleIntegrationController::class, 'disconnect']);
        Route::get('staff-duties',                 [\App\Http\Controllers\StaffDutyController::class, 'index']);
        Route::post('staff-duties',                [\App\Http\Controllers\StaffDutyController::class, 'store']);
        Route::delete('staff-duties/{id}',         [\App\Http\Controllers\StaffDutyController::class, 'destroy'])->whereNumber('id');
        Route::get('ai-settings',                  [\App\Http\Controllers\LessonNoteController::class, 'aiSettings']);
        Route::put('ai-settings',                  [\App\Http\Controllers\LessonNoteController::class, 'saveAiSettings']);
        Route::post('ai-settings/test',            [\App\Http\Controllers\LessonNoteController::class, 'testAi']);

        // Admin → Reports (leadership and finance; checked in the controller)
        Route::get('school-reports/catalog',  [\App\Http\Controllers\ReportsController::class, 'catalog']);
        Route::get('school-reports/{key}',    [\App\Http\Controllers\ReportsController::class, 'show'])->where('key', '[a-z_]+');

        // School forms (ouch / head injury, medicine, diaries, class / school / nurse reports) — access rules in CareRecordController.
        Route::get('care-records/types',              [\App\Http\Controllers\CareRecordController::class, 'types']);
        Route::get('care-records/settings',           [\App\Http\Controllers\CareRecordController::class, 'settings']);
        Route::put('care-records/settings',           [\App\Http\Controllers\CareRecordController::class, 'saveSettings']);
        Route::post('care-records/{id}/approve',      [\App\Http\Controllers\CareRecordController::class, 'approve'])->whereNumber('id');
        Route::post('care-records/{id}/return',       [\App\Http\Controllers\CareRecordController::class, 'sendBack'])->whereNumber('id');
        Route::get('care-records/prefill',            [\App\Http\Controllers\CareRecordController::class, 'prefill']);
        Route::get('care-records',                    [\App\Http\Controllers\CareRecordController::class, 'index']);
        Route::post('care-records',                   [\App\Http\Controllers\CareRecordController::class, 'store']);
        Route::get('care-records/{id}',               [\App\Http\Controllers\CareRecordController::class, 'show'])->whereNumber('id');
        Route::put('care-records/{id}',               [\App\Http\Controllers\CareRecordController::class, 'update'])->whereNumber('id');
        Route::delete('care-records/{id}',            [\App\Http\Controllers\CareRecordController::class, 'destroy'])->whereNumber('id');
        Route::post('care-records/{id}/respond',      [\App\Http\Controllers\CareRecordController::class, 'respond'])->whereNumber('id');
        Route::get('care-records/{id}/history',       [\App\Http\Controllers\CareRecordController::class, 'history'])->whereNumber('id');
        // Imprest & requisitions — any staff requests; admin / finance approve, pay out, edit, delete (all logged).
        Route::get('requisitions-history',            [\App\Http\Controllers\RequisitionController::class, 'history']);
        Route::get('requisitions',                    [\App\Http\Controllers\RequisitionController::class, 'index']);
        Route::post('requisitions',                   [\App\Http\Controllers\RequisitionController::class, 'store']);
        Route::get('requisitions/{id}',               [\App\Http\Controllers\RequisitionController::class, 'show'])->whereNumber('id');
        Route::put('requisitions/{id}',               [\App\Http\Controllers\RequisitionController::class, 'update'])->whereNumber('id');
        Route::delete('requisitions/{id}',            [\App\Http\Controllers\RequisitionController::class, 'destroy'])->whereNumber('id');
        Route::post('requisitions/{id}/decide',       [\App\Http\Controllers\RequisitionController::class, 'decide'])->whereNumber('id');
        Route::post('requisitions/{id}/disburse',     [\App\Http\Controllers\RequisitionController::class, 'disburse'])->whereNumber('id');
        Route::post('requisitions/{id}/retire',       [\App\Http\Controllers\RequisitionController::class, 'retire'])->whereNumber('id');
        Route::post('requisitions/{id}/cancel',       [\App\Http\Controllers\RequisitionController::class, 'cancel'])->whereNumber('id');

        // Practice quizzes on the student portal (teachers write them; students take them). Rules in the controller.
        Route::get('practice-quizzes',               [\App\Http\Controllers\PracticeQuizController::class, 'index']);
        Route::post('practice-quizzes',              [\App\Http\Controllers\PracticeQuizController::class, 'store']);
        Route::get('practice-quizzes/{id}',          [\App\Http\Controllers\PracticeQuizController::class, 'show'])->whereNumber('id');
        Route::put('practice-quizzes/{id}',          [\App\Http\Controllers\PracticeQuizController::class, 'update'])->whereNumber('id');
        Route::delete('practice-quizzes/{id}',       [\App\Http\Controllers\PracticeQuizController::class, 'destroy'])->whereNumber('id');
        Route::post('practice-quizzes/{id}/submit',  [\App\Http\Controllers\PracticeQuizController::class, 'submit'])->whereNumber('id');
        Route::get('practice-quizzes/{id}/results',  [\App\Http\Controllers\PracticeQuizController::class, 'results'])->whereNumber('id');

        // School Story / Class Story feed (scoped to the viewer); teachers post to their classes.
        Route::get('stories/feed',              [\App\Http\Controllers\StoryFeedController::class, 'feed']);
        Route::middleware(['role:school_admin,principal,vice_principal,admin,teacher,class_teacher,subject_teacher,year_tutor,hod,care_assistant'])
            ->post('stories/post',              [\App\Http\Controllers\StoryFeedController::class, 'post']);
        Route::post('stories/{story}/like',     [\App\Http\Controllers\StoryFeedController::class, 'like'])->whereNumber('story');
        Route::get('stories/{story}/viewers',   [\App\Http\Controllers\StoryFeedController::class, 'viewers'])->whereNumber('story');
        Route::delete('stories/{story}/remove', [\App\Http\Controllers\StoryFeedController::class, 'remove'])->whereNumber('story');

        // Stories read + react (everyone)
        Route::prefix('stories')->group(function () {
            Route::get('/',                              [StoryController::class, 'index']);
            Route::get('{story}',                        [StoryController::class, 'show']);
            Route::post('{story}/react',                 [StoryController::class, 'react']);
            Route::delete('{story}/unreact',             [StoryController::class, 'unreact']);
            Route::post('{story}/comments',              [StoryController::class, 'comment']);
            Route::delete('{story}/comments/{comment}',  [StoryController::class, 'deleteComment']);
            Route::post('{story}/share',                 [StoryController::class, 'share']);
        });

        // Houses / Sports read (everyone)
        Route::get('houses/competitions',        [HouseController::class, 'getCompetitions']);
        Route::get('houses/{house}/members',     [HouseController::class, 'getMembers']);
        Route::get('houses/{house}/points',      [HouseController::class, 'getPoints']);
        Route::get('houses',                     [HouseController::class, 'index']);
        Route::get('houses/{house}',             [HouseController::class, 'show']);
        Route::get('sports/activities',          [SportController::class, 'getActivities']);
        Route::get('sports/teams',               [SportController::class, 'getTeams']);
        Route::get('sports/events',              [SportController::class, 'getEvents']);

        // Achievements read (everyone)
        Route::get('achievements',                         [AchievementController::class, 'index']);
        Route::get('achievements/{achievement}',           [AchievementController::class, 'show']);
        Route::get('achievements/student/{student_id}',    [AchievementController::class, 'getStudentAchievements']);

        // Library browse + borrow (everyone)
        Route::prefix('library')->group(function () {
            Route::get('books',              [LibraryController::class, 'getBooks']);
            Route::get('books/{id}',         [LibraryController::class, 'getBook']);
            Route::get('categories',         [LibraryController::class, 'listCategories']);
            Route::get('requests',           [LibraryController::class, 'listRequests']);
            Route::post('requests',          [LibraryController::class, 'storeRequest']);
            Route::post('requests/{id}/cancel', [LibraryController::class, 'cancelRequest']);
            Route::get('digital-resources',  [LibraryController::class, 'getDigitalResources']);
            Route::get('digital-resources/{id}/download', [LibraryController::class, 'downloadDigitalResource']);
            Route::get('stats',              [LibraryController::class, 'getStats']);
            Route::get('help-resources',     [LibraryController::class, 'listHelpResources']);
            Route::get('borrowed',           [LibraryController::class, 'getBorrowed']);
            Route::post('borrow',            [LibraryController::class, 'borrow']);
            Route::post('return',            [LibraryController::class, 'returnBook']);
            Route::post('lost',              [LibraryController::class, 'markLost']);
        });

        // SEN & Wellbeing — row-level rules live in WellbeingController.
        Route::middleware(['role:school_admin,principal,vice_principal,admin,teacher,class_teacher,subject_teacher,year_tutor,hod,care_assistant,sen_facilitator,sen_therapist,counsellor,nurse'])->prefix('wellbeing')->group(function () {
            Route::get('overview',                 [\App\Http\Controllers\WellbeingController::class, 'overview']);
            Route::get('sen',                      [\App\Http\Controllers\WellbeingController::class, 'senIndex']);
            Route::get('sen-weekly',               [\App\Http\Controllers\SenWeeklyReportController::class, 'index']);
            Route::post('sen-weekly',              [\App\Http\Controllers\SenWeeklyReportController::class, 'save']);
            Route::get('sen-weekly/student/{studentId}', [\App\Http\Controllers\SenWeeklyReportController::class, 'history']);
            Route::post('sen',                     [\App\Http\Controllers\WellbeingController::class, 'senSave']);
            Route::get('students/{studentId}',     [\App\Http\Controllers\WellbeingController::class, 'student']);
            Route::get('plans',                    [\App\Http\Controllers\WellbeingController::class, 'plans']);
            Route::post('plans',                   [\App\Http\Controllers\WellbeingController::class, 'savePlan']);
            Route::put('plans/{id}',               [\App\Http\Controllers\WellbeingController::class, 'savePlan']);
            Route::get('sessions',                 [\App\Http\Controllers\WellbeingController::class, 'sessions']);
            Route::post('sessions',                [\App\Http\Controllers\WellbeingController::class, 'storeSession']);
            Route::get('referrals',                [\App\Http\Controllers\WellbeingController::class, 'referrals']);
            Route::post('referrals',               [\App\Http\Controllers\WellbeingController::class, 'storeReferral']);
            Route::put('referrals/{id}',           [\App\Http\Controllers\WellbeingController::class, 'updateReferral']);
            Route::get('care-logs',                [\App\Http\Controllers\WellbeingController::class, 'careLogs']);
            Route::post('care-logs',               [\App\Http\Controllers\WellbeingController::class, 'storeCareLog']);
            Route::delete('care-logs/{id}',        [\App\Http\Controllers\WellbeingController::class, 'deleteCareLog']);
            Route::get('care-assignments',         [\App\Http\Controllers\WellbeingController::class, 'careAssignments']);
            Route::put('care-assignments',         [\App\Http\Controllers\WellbeingController::class, 'saveCareAssignment']);
        });
        Route::middleware(['role:guardian,parent'])->get('wellbeing/my-children/care-logs', [\App\Http\Controllers\WellbeingController::class, 'myChildrenCareLogs']);

        // Classroom (one per subject) and e-Lab — membership rules live in ClassroomController.
        Route::middleware(['role:school_admin,principal,vice_principal,admin,teacher,class_teacher,subject_teacher,year_tutor,hod,student,guardian,parent'])->group(function () {
            Route::get('classroom',                              [\App\Http\Controllers\ClassroomController::class, 'index']);
            Route::get('classroom/todo',                         [\App\Http\Controllers\ClassroomController::class, 'todo']);
            Route::get('classroom/my-children',                  [\App\Http\Controllers\ClassroomController::class, 'myChildren']);
            Route::get('classroom/updates',                      [\App\Http\Controllers\ClassroomController::class, 'updates']);
            Route::put('classroom/posts/{post}',                 [\App\Http\Controllers\ClassroomController::class, 'updatePost']);
            Route::delete('classroom/posts/{post}',              [\App\Http\Controllers\ClassroomController::class, 'deletePost']);
            Route::get('classroom/posts/{post}/files/{index}',   [\App\Http\Controllers\ClassroomController::class, 'downloadFile']);
            Route::post('classroom/posts/{post}/comments',       [\App\Http\Controllers\ClassroomController::class, 'storeComment']);
            Route::delete('classroom/comments/{comment}',        [\App\Http\Controllers\ClassroomController::class, 'deleteComment']);
            Route::delete('classroom/topics/{topic}',            [\App\Http\Controllers\ClassroomController::class, 'deleteTopic']);
            Route::get('classroom/work/{type}/{id}/comments',    [\App\Http\Controllers\ClassroomController::class, 'privateComments'])->whereIn('type', ['assignment', 'lab']);
            Route::post('classroom/work/{type}/{id}/comments',   [\App\Http\Controllers\ClassroomController::class, 'storePrivateComment'])->whereIn('type', ['assignment', 'lab']);
            Route::get('classroom/{subject}',                    [\App\Http\Controllers\ClassroomController::class, 'show'])->whereNumber('subject');
            Route::get('classroom/{subject}/stream',             [\App\Http\Controllers\ClassroomController::class, 'stream'])->whereNumber('subject');
            Route::get('classroom/{subject}/classwork',          [\App\Http\Controllers\ClassroomController::class, 'classwork'])->whereNumber('subject');
            Route::post('classroom/{subject}/posts',             [\App\Http\Controllers\ClassroomController::class, 'storePost'])->whereNumber('subject');
            Route::post('classroom/{subject}/topics',            [\App\Http\Controllers\ClassroomController::class, 'storeTopic'])->whereNumber('subject');
            Route::post('classroom/{subject}/labs',              [\App\Http\Controllers\ClassroomController::class, 'storeLab'])->whereNumber('subject');
            Route::get('elab/catalog',                           [\App\Http\Controllers\ClassroomController::class, 'catalog']);
            Route::get('elab/{lab}',                             [\App\Http\Controllers\ClassroomController::class, 'showLab'])->whereNumber('lab');
            Route::post('elab/{lab}/submit',                     [\App\Http\Controllers\ClassroomController::class, 'submitLab'])->whereNumber('lab');
            Route::post('elab/{lab}/grade',                      [\App\Http\Controllers\ClassroomController::class, 'gradeLab'])->whereNumber('lab');
            Route::delete('elab/{lab}',                          [\App\Http\Controllers\ClassroomController::class, 'deleteLab'])->whereNumber('lab');
        });

        // Events read (everyone)
        Route::middleware(['module:event_management'])->group(function () {
            Route::get('events/upcoming', [EventController::class, 'getUpcoming']);
            Route::get('events',          [EventController::class, 'index']);
            Route::get('events/{event}',  [EventController::class, 'show']);
            Route::get('calendars',       [CalendarController::class, 'index']);
            Route::get('calendars/{calendar}', [CalendarController::class, 'show']);
            Route::middleware(['capability:event.manage'])->group(function () {
                Route::post('events',              [EventController::class, 'store']);
                Route::put('events/{event}',       [EventController::class, 'update']);
                Route::delete('events/{event}',    [EventController::class, 'destroy']);
                // Reminders about an event (send now or schedule).
                Route::get('events/{event}/reminders',                [\App\Http\Controllers\EventReminderController::class, 'index']);
                Route::get('events/{event}/reminders/preview',        [\App\Http\Controllers\EventReminderController::class, 'preview']);
                Route::post('events/{event}/reminders',               [\App\Http\Controllers\EventReminderController::class, 'store']);
                Route::delete('events/{event}/reminders/{reminder}',  [\App\Http\Controllers\EventReminderController::class, 'destroy']);
                Route::post('calendars',           [CalendarController::class, 'store']);
                Route::put('calendars/{calendar}', [CalendarController::class, 'update']);
                Route::delete('calendars/{calendar}', [CalendarController::class, 'destroy']);
            });
        });

        // CBT take exam + quizzes (students + staff)
        Route::middleware(['module:cbt'])->group(function () {
            Route::prefix('assessments')->group(function () {
                Route::prefix('cbt')->group(function () {
                    Route::get('{exam}/questions',               [QuestionController::class, 'getCBTQuestions']);
                    Route::post('submit',                        [QuestionController::class, 'submitCBTAnswers']);
                    Route::get('session/{sessionId}/status',     [QuestionController::class, 'getCBTSessionStatus']);
                    Route::get('session/{sessionId}/results',    [QuestionController::class, 'getCBTResults']);
                });
                Route::get('cbt/available',                      [CBTController::class, 'availableExams']);
                Route::post('cbt/start',                         [CBTController::class, 'start']);
                Route::post('cbt/submit',                        [CBTController::class, 'submit']);
                Route::post('cbt/submit-answer',                 [CBTController::class, 'submitAnswer']);
                Route::get('cbt/{exam}/questions',               [CBTController::class, 'getQuestions']);
                Route::get('cbt/attempts/{attempt}/status',      [CBTController::class, 'getAttemptStatus']);
                Route::get('cbt/attempts/{attempt}/questions',  [CBTController::class, 'getAttemptQuestions']);
                Route::post('cbt/attempts/{attempt}/verify-identity', [CBTController::class, 'verifyIdentity']);
                Route::post('cbt/attempts/{attempt}/proctor-snapshot', [CBTController::class, 'proctorSnapshot']);
                Route::post('assignments/{assignment}/submit',   [AssignmentController::class, 'submit']);

                // Results/report-cards/scoreboards — academic records, not
                // relevant to operational roles (driver/cleaner/caterer/etc).
                // These previously carried only `module:cbt` with no role
                // check, so any authenticated tenant user (including a
                // driver or caterer) could pull any student's exam results,
                // report card, or class scoreboard — the per-controller
                // scoping helpers treat SCHOOL_WIDE_ROLES as "unrestricted"
                // by design for their own operational routes, which doesn't
                // apply here.
                Route::middleware(['role:school_admin,principal,vice_principal,admin,teacher,class_teacher,subject_teacher,year_tutor,hod,student,guardian,parent'])->group(function () {
                    // Results read (controller scopes by role)
                    Route::prefix('results')->group(function () {
                        Route::get('/student/{studentId}/{termId}/{academicYearId}', [ResultController::class, 'getStudentResult']);
                        Route::get('/student/{studentId}',                           [ResultController::class, 'getStudentResults']);
                    });
                    Route::prefix('checkpoint-report')->group(function () {
                        Route::get('student/{studentId}',     [CheckpointReportController::class, 'studentReport']);
                        Route::get('student/{studentId}/pdf', [CheckpointReportController::class, 'generatePDF']);
                    });
                    Route::prefix('report-cards')->group(function () {
                        // The whole class's report cards in one printable document (staff; each card checks access).
                        Route::middleware('role:school_admin,principal,vice_principal,admin,teacher,class_teacher,subject_teacher,year_tutor,hod')
                            ->get('/class/{classId}/print', [ReportCardController::class, 'classPrint'])->whereNumber('classId');
                        Route::get('/{studentId}/{termId}/{academicYearId}',       [ReportCardController::class, 'getReportCard']);
                        Route::get('/{studentId}/{termId}/{academicYearId}/pdf',   [ReportCardController::class, 'generatePDF']);
                        Route::get('/{studentId}/{termId}/{academicYearId}/print', [ReportCardController::class, 'getPrintableReportCard']);
                    });
                    // Scoreboards read
                    Route::prefix('scoreboards')->group(function () {
                        Route::get('/class/{classId}',          [ScoreboardController::class, 'getScoreboard']);
                        Route::get('/top-performers',           [ScoreboardController::class, 'getTopPerformers']);
                        Route::get('/subject/{subjectId}/toppers', [ScoreboardController::class, 'getSubjectToppers']);
                        Route::get('/class-comparison',         [ScoreboardController::class, 'getClassComparison']);
                    });
                });
                // Grading system read
                Route::prefix('grading-systems')->group(function () {
                    Route::get('/',               [GradingSystemController::class, 'index']);
                    Route::get('/default',        [GradingSystemController::class, 'getDefault']);
                    Route::post('/calculate-grade',[GradingSystemController::class, 'getGradeForScore']);
                });
            });
        });

        // Staff payslips (own records only) — requires fee_management module on plan
        Route::middleware(['module:fee_management', 'module:payroll_management'])->prefix('financial')->group(function () {
            Route::get('payroll/mine', [PayrollController::class, 'mine']);
            Route::get('payroll/{payroll}/pay-stub', [PayrollController::class, 'payStub']);
            Route::get('payroll/{payroll}/pay-stub/print', [PayrollController::class, 'payStubPrint']);
        });

        // Quizzes attempt (everyone)
        Route::get('quizzes',              [QuizController::class, 'index']);
        Route::get('quizzes/{quiz}',       [QuizController::class, 'show']);
        Route::get('quizzes/{quiz}/questions', [QuizController::class, 'getQuestions']);
        Route::get('quizzes/{quiz}/attempts',  [QuizController::class, 'getAttempts']);
        Route::post('quizzes/{quiz}/attempt',  [QuizController::class, 'startAttempt']);
        Route::post('quizzes/{quiz}/submit',   [QuizController::class, 'submit']);
        Route::get('quizzes/{quiz}/results',   [QuizController::class, 'getResults']);

        // Grades read — academic records, not operational roles (driver/
        // cleaner/caterer/etc). Previously had no role gate at all, and the
        // scoping helpers treat SCHOOL_WIDE_ROLES as unrestricted by design
        // for their own operational routes, so any authenticated user could
        // pull any student's or any class's grades.
        Route::middleware(['role:school_admin,principal,vice_principal,admin,teacher,class_teacher,subject_teacher,year_tutor,hod,student,guardian,parent'])->group(function () {
            Route::get('grades/student/{student_id}', [GradeController::class, 'getStudentGrades']);
            Route::get('grades/class/{class_id}',     [GradeController::class, 'getClassGrades']);
        });

        // Guardians — parents manage their own records
        Route::middleware(['role:school_admin,principal,vice_principal,admin,parent,guardian'])->group(function () {
            Route::post('guardians/bulk-delete', [GuardianController::class, 'bulkDestroy']);
            Route::apiResource('guardians', GuardianController::class);
            Route::prefix('guardians')->group(function () {
                Route::get('me/students',                   [GuardianController::class, 'getMyStudents']);
                Route::get('me/students/{studentId}/activity', [GuardianController::class, 'getWardActivity']);
                Route::post('{guardian}/assign-student',    [GuardianController::class, 'assignStudent']);
                Route::delete('{guardian}/remove-student',  [GuardianController::class, 'removeStudent']);
                Route::get('{guardian}/students',           [GuardianController::class, 'getStudents']);
                Route::get('{guardian}/notifications',      [GuardianController::class, 'getNotifications']);
                Route::get('{guardian}/messages',           [GuardianController::class, 'getMessages']);
                Route::get('{guardian}/payments',           [GuardianController::class, 'getPayments']);
            });
        });

        // Student/guardian self-service: view own (or own child's) attendance.
        // StudentController::attendance() already enforces row-level scoping
        // (ownStudentId / accessibleStudentIdsForGuardian / accessibleClassIds) —
        // it was previously unreachable for student/guardian/parent because the
        // route sat only in the staff-only "Students read" group above.
        Route::middleware(['role:school_admin,principal,vice_principal,admin,teacher,class_teacher,subject_teacher,year_tutor,hod,student,guardian,parent', 'module:student_management'])->group(function () {
            Route::get('students/{student}/attendance', [StudentController::class, 'attendance']);
            Route::get('students/{student}/assignments', [StudentController::class, 'assignments']);
        });

        Route::middleware(['module:academic_management'])->prefix('teacher-reports')->group(function () {
            Route::get('/', [TeacherPeriodicReportController::class, 'index']);
            Route::post('/', [TeacherPeriodicReportController::class, 'store']);
            Route::put('{id}', [TeacherPeriodicReportController::class, 'update']);
            Route::post('{id}/submit', [TeacherPeriodicReportController::class, 'submit']);
        });

        // Livestream — view/join (everyone); create/manage (staff+)
        Route::middleware(['module:livestream'])->group(function () {
            Route::prefix('livestreams')->group(function () {
                Route::get('config',                     [LivestreamController::class, 'config']);
                Route::get('/',                          [LivestreamController::class, 'index']);
                Route::get('{livestream}',               [LivestreamController::class, 'show']);
                Route::post('{livestream}/join',         [LivestreamController::class, 'join']);
                Route::post('{livestream}/leave',        [LivestreamController::class, 'leave']);
                Route::get('{livestream}/attendance',    [LivestreamController::class, 'attendance']);
            });
            Route::middleware(['role:school_admin,principal,vice_principal,admin,teacher,class_teacher,subject_teacher,year_tutor,hod'])->group(function () {
                Route::prefix('livestreams')->group(function () {
                    Route::post('/',                     [LivestreamController::class, 'store']);
                    Route::put('{livestream}',           [LivestreamController::class, 'update']);
                    Route::delete('{livestream}',        [LivestreamController::class, 'destroy']);
                    Route::post('{livestream}/start',    [LivestreamController::class, 'start']);
                    Route::post('{livestream}/end',      [LivestreamController::class, 'end']);
                });
            });

            // Meetings — class, staff, 1:1; Meet or Mux; recordings (async provisioning)
            Route::prefix('meetings')->group(function () {
                Route::get('config', [SchoolMeetingController::class, 'config']);
                Route::get('directory', [SchoolMeetingController::class, 'directory']);
                Route::get('/', [SchoolMeetingController::class, 'index']);
                Route::post('/', [SchoolMeetingController::class, 'store']);
                Route::get('{meeting}', [SchoolMeetingController::class, 'show']);
                Route::get('{meeting}/recording', [SchoolMeetingController::class, 'recording']);
                Route::post('{meeting}/start', [SchoolMeetingController::class, 'start']);
                Route::post('{meeting}/end', [SchoolMeetingController::class, 'end']);
            });
        });

        // ── DROPDOWNS ─────────────────────────────────────────────────────
        // Any authenticated tenant user may call this — it powers every
        // create/edit form with a single request instead of ~12 individual ones.
        Route::get('dropdowns', [DropdownController::class, 'all']);

        // Academic directory (read) — reference data (years/terms/classes/arms)
        // needed to power dropdowns and filters everywhere, including student/
        // guardian pages (My Results, My Timetable). Module-gated only, not
        // role-restricted: if the school has academic_management enabled,
        // every authenticated tenant user can read this reference data.
        Route::middleware(['module:academic_management'])->group(function () {
            Route::get('academic-years', [AcademicYearController::class, 'index']);
            Route::get('academic-years/{academicYear}', [AcademicYearController::class, 'show']);
            Route::get('terms', [TermController::class, 'index']);
            Route::get('terms/{term}', [TermController::class, 'show']);
            Route::get('classes', [ClassController::class, 'index']);
            Route::get('classes/{class}', [ClassController::class, 'show']);
            Route::get('arms', [ArmController::class, 'index']);
            Route::get('arms/{arm}', [ArmController::class, 'show']);
            Route::get('arms/class/{classId}', [ArmController::class, 'getByClass']);
            Route::get('subjects', [SubjectController::class, 'index']);
            Route::get('subjects/{subject}', [SubjectController::class, 'show']);
        });

        // Class/arm roster (full student list) — staff-tier only, not students/
        // guardians (a classmate roster is more than a student needs for their
        // own pages, unlike the plain reference data above).
        Route::middleware([
            'role:school_admin,principal,vice_principal,admin,teacher,class_teacher,subject_teacher,year_tutor,hod,accountant,librarian,nurse,driver,security,housemaster,staff,caterer,cleaner,care_assistant,sen_facilitator,sen_therapist,counsellor',
            'module:academic_management',
        ])->group(function () {
            Route::get('classes/{class}/students', [ClassController::class, 'getStudents']);
            Route::get('arms/{armId}/students', [ArmController::class, 'getStudents']);
        });

        // ── ACADEMIC STAFF ────────────────────────────────────────────────
        // school_admin, principal, vice_principal, admin,
        // teacher, class_teacher, subject_teacher, year_tutor, hod
        Route::middleware(['role:school_admin,principal,vice_principal,admin,teacher,class_teacher,subject_teacher,year_tutor,hod'])->group(function () {

            // Users read (staff can look up colleagues)
            Route::get('users',       [UserController::class, 'index']);
            Route::get('users/{user}',[UserController::class, 'show']);

            // Academic read — academic-years/terms/classes/arms/subjects moved to
            // the broader "Academic directory" group above (registering the same
            // method+URI twice makes the later definition silently replace the
            // earlier one in Laravel's route collection, so duplicating them
            // here would have clobbered that group's wider role list).
            Route::middleware(['module:academic_management'])->group(function () {
                Route::get('departments',                     [DepartmentController::class, 'index']);
                Route::get('departments/{department}',        [DepartmentController::class, 'show']);
                Route::get('class-levels',                    [ClassLevelController::class, 'index']);
            });

            // Students read — results (teacher-tier); assignments moved to student/guardian group above
            Route::middleware(['module:student_management'])->group(function () {
                Route::get('students/{student}/results',      [StudentController::class, 'results']);
            });

            // Teachers read
            Route::middleware(['module:teacher_management'])->group(function () {
                Route::get('teachers',                        [TeacherController::class, 'index']);
                Route::get('teachers/{teacher}',              [TeacherController::class, 'show']);
                Route::get('teachers/{teacher}/classes',      [TeacherController::class, 'classes']);
                Route::get('teachers/{teacher}/subjects',     [TeacherController::class, 'subjects']);
                Route::get('teachers/{teacher}/students',     [TeacherController::class, 'students']);
            });

            // Exams + Assignments CRUD (own), Results generate+view (scoped in controller)
            Route::middleware(['module:cbt'])->group(function () {
                Route::prefix('assessments')->group(function () {
                    Route::apiResource('exams', ExamController::class);
                    Route::post('exams/{exam}/publish',                          [ExamController::class, 'publish']);
                    Route::post('exams/{exam}/unpublish',                        [ExamController::class, 'unpublish']);
                    Route::get('exams/{exam}/questions',                              [ExamController::class, 'questions']);
                    Route::put('exams/{exam}/questions/{questionId}',              [ExamController::class, 'updateQuestion']);
                    Route::delete('exams/{exam}/questions/{questionId}',           [ExamController::class, 'deleteQuestion']);
                    Route::get('exams/{exam}/attempts',                          [ExamController::class, 'attempts']);
                    Route::get('cbt-reports',                                    [\App\Http\Controllers\CbtReportController::class, 'index']);
                    Route::get('cbt-reports/student/{studentId}',                [\App\Http\Controllers\CbtReportController::class, 'studentHistory'])->whereNumber('studentId');
                    Route::get('exams/{exam}/cbt-report',                        [\App\Http\Controllers\CbtReportController::class, 'show']);
                    Route::get('exams/{exam}/cbt-report/students/{studentId}',   [\App\Http\Controllers\CbtReportController::class, 'student'])->whereNumber('studentId');
                    Route::get('exams/{exam}/attempts/{attemptId}',              [ExamController::class, 'attemptDetail']);
                    Route::put('exams/{exam}/attempts/{attemptId}/grade',        [ExamController::class, 'gradeAttempt']);
                    Route::post('exams/{exam}/students/{studentId}/reset',       [\App\Http\Controllers\CbtResetController::class, 'reset'])->whereNumber('studentId');
                    Route::get('exams/{exam}/written-scores', [ExamSubmissionController::class, 'showGrid']);
                    Route::post('exams/{exam}/written-scores', [ExamSubmissionController::class, 'bulkUpsert']);
                    Route::get('broadsheet/class/{classId}/excel', [BroadsheetController::class, 'exportClassExcel']);
                    Route::get('broadsheet/class/{classId}/csv', [BroadsheetController::class, 'exportClassCsv']);
                    Route::get('broadsheet/class/{classId}/print', [BroadsheetController::class, 'exportClassPrint']);
                    Route::get('broadsheet/class/{classId}/pdf', [BroadsheetController::class, 'exportClassPdf']);
                    Route::apiResource('assignments', AssignmentController::class)->except(['destroy']);
                    Route::get('assignments/{assignment}/submissions',           [AssignmentController::class, 'getSubmissions']);
                    Route::put('assignments/{assignment}/grade',                 [AssignmentController::class, 'grade']);
                    // Question-based assignment routes
                    Route::get('assignments/{assignment}/questions',             [AssignmentController::class, 'listQuestions']);
                    Route::post('assignments/{assignment}/questions',            [AssignmentController::class, 'addQuestion']);
                    Route::put('assignments/{assignment}/questions/{questionId}', [AssignmentController::class, 'updateQuestion']);
                    Route::delete('assignments/{assignment}/questions/{questionId}', [AssignmentController::class, 'removeQuestion']);
                    Route::post('assignments/{assignment}/submit-answers',       [AssignmentController::class, 'submitAnswers']);
                    Route::get('assignments/{assignment}/question-responses',    [AssignmentController::class, 'questionResponses']);
                    Route::put('assignments/{assignment}/grade-questions',       [AssignmentController::class, 'gradeQuestions']);

                    // CA
                    Route::prefix('continuous-assessments')->group(function () {
                        Route::get('/',                            [ContinuousAssessmentController::class, 'index']);
                        Route::post('/',                           [ContinuousAssessmentController::class, 'store']);
                        Route::put('/{id}',                        [ContinuousAssessmentController::class, 'update']);
                        Route::delete('/{id}',                     [ContinuousAssessmentController::class, 'destroy']);
                        Route::post('/{id}/record-scores',         [ContinuousAssessmentController::class, 'recordScores']);
                        Route::get('/{id}/scores',                 [ContinuousAssessmentController::class, 'getScores']);
                        Route::get('/{id}/grid',                   [ContinuousAssessmentController::class, 'gridScores']);
                        Route::get('/student/{studentId}/scores',  [ContinuousAssessmentController::class, 'getStudentScores']);
                        // Question-based CA
                        Route::get('/{id}/questions',              [ContinuousAssessmentController::class, 'listQuestions']);
                        Route::post('/{id}/questions',             [ContinuousAssessmentController::class, 'addQuestion']);
                        Route::put('/{id}/questions/{questionId}', [ContinuousAssessmentController::class, 'updateQuestion']);
                        Route::delete('/{id}/questions/{questionId}', [ContinuousAssessmentController::class, 'removeQuestion']);
                        Route::post('/{id}/submit-answers',        [ContinuousAssessmentController::class, 'submitAnswers']);
                        Route::get('/{id}/question-responses',     [ContinuousAssessmentController::class, 'questionResponses']);
                        Route::put('/{id}/grade-questions',        [ContinuousAssessmentController::class, 'gradeQuestions']);
                    });

                    // Mark sheet: every student's CA + exam scores for one class/subject/term in one grid.
                    Route::get('marksheet',  [\App\Http\Controllers\MarkSheetController::class, 'show']);
                    // Mark Sheet → comments and height / weight for a class (rights checked in the controller)
                    Route::get('remarks', [\App\Http\Controllers\ResultRemarksController::class, 'index']);
                    Route::put('remarks', [\App\Http\Controllers\ResultRemarksController::class, 'save']);
                    Route::post('marksheet', [\App\Http\Controllers\MarkSheetController::class, 'save']);
                    Route::post('marksheet/copy-columns', [\App\Http\Controllers\MarkSheetController::class, 'copyColumns']);

                    // Psychomotor
                    Route::prefix('psychomotor-assessments')->group(function () {
                        Route::get('config/class/{classId}',                 [PsychomotorAssessmentController::class, 'getConfigForClass']);
                        Route::get('class/{classId}',                         [PsychomotorAssessmentController::class, 'getByClass']);
                        Route::get('{studentId}/{termId}/{academicYearId}',   [PsychomotorAssessmentController::class, 'show']);
                        Route::post('/',                                     [PsychomotorAssessmentController::class, 'store']);
                        Route::post('bulk',                                  [PsychomotorAssessmentController::class, 'bulkStore']);
                        Route::delete('{id}',                                [PsychomotorAssessmentController::class, 'destroy']);
                    });

                    // Result configuration (read-only for staff)
                    Route::get('result-configurations/for-class/{classId}', [\App\Http\Controllers\ResultConfigurationController::class, 'forClass']);

                    // Results generate + view class (scoped in controller)
                    Route::prefix('results')->group(function () {
                        Route::post('generate',              [ResultController::class, 'generateResults']);
                        Route::post('mid-term/generate',     [ResultController::class, 'generateMidTermResults']);
                        Route::post('end-term/generate',     [ResultController::class, 'generateEndOfTermResults']);
                        Route::get('class/{classId}',        [ResultController::class, 'getClassResults']);
                        Route::post('{resultId}/comments',   [ResultController::class, 'addComments']);
                    });

                    // CBT question creation
                    Route::post('cbt/{exam}/questions/create', [QuestionController::class, 'createCBTQuestions']);
                    Route::post('questions/upload-media', [QuestionController::class, 'uploadMedia']);
                    Route::post('exams/{exam}/questions/bulk-upload', [ExamController::class, 'bulkUploadQuestions']);

                    // Analytics
                    Route::prefix('analytics')->group(function () {
                        Route::get('/school',                        [AnalyticsController::class, 'getSchoolAnalytics']);
                        Route::get('/class/{classId}',               [AnalyticsController::class, 'getClassAnalytics']);
                        Route::get('/subject/{subjectId}',           [AnalyticsController::class, 'getSubjectAnalytics']);
                        Route::get('/student/{studentId}/trend',     [AnalyticsController::class, 'getStudentTrend']);
                        Route::get('/comparative',                   [AnalyticsController::class, 'getComparativeAnalytics']);
                        Route::get('/student/{studentId}/prediction',[AnalyticsController::class, 'getPrediction']);
                    });
                });

                // Question bank
                Route::prefix('question-bank')->group(function () {
                    Route::get('/',                   [QuestionBankController::class, 'index']);
                    Route::post('/',                  [QuestionBankController::class, 'store']);
                    Route::get('statistics',          [QuestionBankController::class, 'statistics']);
                    Route::get('for-exam',            [QuestionBankController::class, 'getQuestionsForExam']);
                    Route::get('{questionBank}',      [QuestionBankController::class, 'show']);
                    Route::put('{questionBank}',      [QuestionBankController::class, 'update']);
                    Route::delete('{questionBank}',   [QuestionBankController::class, 'destroy']);
                    Route::post('{questionBank}/duplicate', [QuestionBankController::class, 'duplicate']);
                });

                // Quizzes write
                Route::post('quizzes',              [QuizController::class, 'store']);
                Route::put('quizzes/{quiz}',        [QuizController::class, 'update']);
                Route::delete('quizzes/{quiz}',     [QuizController::class, 'destroy']);
                Route::post('quizzes/{quiz}/questions', [QuizController::class, 'addQuestion']);

                // Grades write
                Route::post('grades',               [GradeController::class, 'store']);
                Route::put('grades/{grade}',        [GradeController::class, 'update']);
                Route::delete('grades/{grade}',     [GradeController::class, 'destroy']);

                // Bulk CSV file uploads (queue + WebSocket progress) — students/
                // teachers/staff types are admin-only (enforced in the controller);
                // scores type is open to teachers for their own classes/subjects.
                Route::prefix('bulk-upload')->group(function () {
                    Route::post('/', [\App\Http\Controllers\BulkUploadController::class, 'upload']);
                    Route::get('/', [\App\Http\Controllers\BulkUploadController::class, 'list']);
                    Route::get('{uploadId}/status', [\App\Http\Controllers\BulkUploadController::class, 'status']);
                    Route::post('{uploadId}/cancel', [\App\Http\Controllers\BulkUploadController::class, 'cancel']);
                    Route::get('template/{type}/download', [\App\Http\Controllers\BulkUploadController::class, 'downloadTemplate']);
                    Route::get('template/{type}/info', [\App\Http\Controllers\BulkUploadController::class, 'templateInfo']);
                });

                // Results generation (outer prefix)
                Route::prefix('results')->group(function () {
                    Route::post('generate',              [ResultController::class, 'generateResults']);
                    Route::post('mid-term/generate',    [ResultController::class, 'generateMidTermResults']);
                    Route::post('end-term/generate',    [ResultController::class, 'generateEndOfTermResults']);
                    Route::post('annual/generate',      [ResultController::class, 'generateAnnualResults']);
                    Route::get('student/{studentId}',   [ResultController::class, 'getStudentResults']);
                    Route::get('class/{classId}',       [ResultController::class, 'getClassResults']);
                });
            });

            // Timetable entry CRUD (teachers/admins)
            Route::post('timetable',             [TimetableController::class, 'store']);
            Route::get('timetable/{timetable}',  [TimetableController::class, 'show']);
            Route::put('timetable/{timetable}',  [TimetableController::class, 'update']);
            Route::delete('timetable/{timetable}',[TimetableController::class, 'destroy']);

            // Reports (staff can view academic/attendance/performance)
            Route::get('reports/academic',     [ReportController::class, 'academic']);
            Route::get('reports/attendance',   [ReportController::class, 'attendance']);
            Route::get('reports/performance',  [ReportController::class, 'performance']);
        });

        // Attendance mark + view (scoped in controller) — also open to on-site
        // operational roles whose dashboards surface this page (housemaster
        // supervises boarding attendance, security logs gate-in/out, staff/
        // cleaner/caterer view their own record).
        // Self clock-in/out — every staff role, on by default; Role Access can switch it off
        // per role or per user ('attendance.self_clock_in').
        Route::middleware(['capability:attendance.self_clock_in', 'module:attendance_management'])
            ->post('attendance/clock-in-out', [AttendanceController::class, 'clockInOut']);
        Route::middleware(['capability:attendance.self_clock_in', 'module:attendance_management'])
            ->get('attendance/my-status', [AttendanceController::class, 'myStatus']);
        // Scanning the school's clock-in QR code — staff and students (checked in the controller).
        Route::middleware(['module:attendance_management'])
            ->post('attendance/qr-clock', [\App\Http\Controllers\StaffAttendanceController::class, 'qrClock']);
        Route::get('users/me/clock-pin', [\App\Http\Controllers\StaffAttendanceController::class, 'myPin']);
        Route::put('users/me/clock-pin', [\App\Http\Controllers\StaffAttendanceController::class, 'myPin']);
        Route::get('users/me/passkeys', [\App\Http\Controllers\StaffAttendanceController::class, 'myPasskeys']);
        Route::post('users/me/passkeys/options', [\App\Http\Controllers\StaffAttendanceController::class, 'passkeyRegisterOptions']);
        Route::post('users/me/passkeys', [\App\Http\Controllers\StaffAttendanceController::class, 'passkeyRegister']);
        Route::delete('users/me/passkeys/{id}', [\App\Http\Controllers\StaffAttendanceController::class, 'passkeyDestroy'])->whereNumber('id');
        Route::middleware('role:guardian,parent')->get('users/me/children-pins', [\App\Http\Controllers\StaffAttendanceController::class, 'childrenPins']);
        Route::middleware('role:guardian,parent')->put('users/me/children-pins', [\App\Http\Controllers\StaffAttendanceController::class, 'childrenPins']);

        Route::middleware(['role:school_admin,principal,vice_principal,admin,teacher,class_teacher,subject_teacher,year_tutor,hod,staff,housemaster,security,cleaner,caterer,care_assistant,sen_facilitator,sen_therapist,counsellor', 'module:attendance_management'])->group(function () {
            Route::prefix('attendance')->group(function () {
                Route::get('/',                          [AttendanceController::class, 'index']);
                Route::get('reports',                    [AttendanceController::class, 'reports']);
                Route::get('students',                   [AttendanceController::class, 'students']);
                Route::get('teachers',                   [AttendanceController::class, 'teachers']);
                Route::get('class/{class_id}',           [AttendanceController::class, 'getClassAttendance']);
                Route::get('student/{student_id}',       [AttendanceController::class, 'getStudentAttendance']);
                Route::post('mark',                      [AttendanceController::class, 'mark']);
                // Every member of staff (teachers and non-teaching staff), the staff report and the QR code.
                Route::get('staff',                      [\App\Http\Controllers\StaffAttendanceController::class, 'index']);
                Route::post('staff/mark',                [\App\Http\Controllers\StaffAttendanceController::class, 'mark']);
                Route::post('staff/shift',               [\App\Http\Controllers\StaffAttendanceController::class, 'assignShift']);
                Route::get('staff/report',               [\App\Http\Controllers\StaffAttendanceController::class, 'report']);
                Route::get('qr',                         [\App\Http\Controllers\StaffAttendanceController::class, 'qr']);
                Route::post('qr',                        [\App\Http\Controllers\StaffAttendanceController::class, 'qrUpdate']);
                Route::get('clock-pins',                 [\App\Http\Controllers\StaffAttendanceController::class, 'pins']);
                Route::post('clock-pins',                [\App\Http\Controllers\StaffAttendanceController::class, 'generatePins']);
                Route::delete('clock-pins/{userId}/fingerprints', [\App\Http\Controllers\StaffAttendanceController::class, 'passkeyRemoveFor'])->whereNumber('userId');


                // Term totals (days opened/present/absent) entered by the class teacher.
                Route::get('term-summary',               [\App\Http\Controllers\TermAttendanceSummaryController::class, 'index']);
                Route::put('term-summary',               [\App\Http\Controllers\TermAttendanceSummaryController::class, 'save']);

                Route::put('{id}',                       [AttendanceController::class, 'update']);
                Route::delete('{id}',                    [AttendanceController::class, 'destroy']);
                Route::get('{id}',                       [AttendanceController::class, 'show']);
            });
        });

        // Students list/show — row-level scoping enforced in the controller, so
        // it's safe to open to every specialist/operational role whose dashboard
        // links here (accountant billing, librarian borrower lookup, nurse/driver/
        // housemaster roster, staff/security/caterer/cleaner directory lookup).
        Route::middleware(['role:school_admin,principal,vice_principal,admin,teacher,class_teacher,subject_teacher,year_tutor,hod,accountant,librarian,nurse,driver,housemaster,staff,caterer,cleaner,security,care_assistant,sen_facilitator,sen_therapist,counsellor', 'module:student_management'])->group(function () {
            Route::get('students/{student}', [StudentController::class, 'show']);
            // Edit / delete: Role Access decides (student.update / student.delete, checked in the
            // controller), so a school can let teachers edit their pupils.
            Route::middleware(['module:student_management'])->group(function () {
                Route::put('students/{student}',    [StudentController::class, 'update']);
                Route::delete('students/{student}', [StudentController::class, 'destroy']);
            });
        });

        Route::middleware(['role:school_admin,principal,vice_principal,admin,teacher,class_teacher,subject_teacher,year_tutor,hod,accountant,librarian,nurse,driver,housemaster,staff,caterer,cleaner,care_assistant,sen_facilitator,sen_therapist,counsellor', 'module:student_management'])->group(function () {
            Route::get('students',           [StudentController::class, 'index']);
        });

        // A student may view their own subjects too (self-scoped in the controller).
        Route::middleware(['role:school_admin,principal,vice_principal,admin,teacher,class_teacher,subject_teacher,year_tutor,hod,student'])->group(function () {
            Route::get('students/{student}/subjects', [StudentController::class, 'subjects']);
        });

        // ── Preschool Progress Report: class teachers enter ratings, comments, vitals and the
        // portfolio for their own classes (checked in the controller); leadership sets it up below.
        Route::middleware(['role:school_admin,principal,vice_principal,admin,teacher,class_teacher,subject_teacher,year_tutor,hod'])->prefix('checkpoint-report')->group(function () {
            Route::get('my-configs',                       [CheckpointReportController::class, 'myConfigs']);
            Route::get('configs/{configId}/domains',       [CheckpointReportController::class, 'getDomains']);
            Route::get('configs/{configId}/checkpoints',   [CheckpointReportController::class, 'getCheckpoints']);
            Route::post('grades',                          [CheckpointReportController::class, 'recordGrades']);
            Route::post('grades/class',                    [CheckpointReportController::class, 'recordClassGrades']);
            Route::post('vitals',                          [CheckpointReportController::class, 'recordVitals']);
            Route::post('comments',                        [CheckpointReportController::class, 'recordDomainComment']);
            Route::post('extra-comments',                  [CheckpointReportController::class, 'saveExtraComment']);
            Route::delete('extra-comments/{id}',           [CheckpointReportController::class, 'deleteExtraComment'])->whereNumber('id');
            Route::post('portfolio',                       [CheckpointReportController::class, 'uploadPortfolio']);
            Route::put('portfolio/{id}',                   [CheckpointReportController::class, 'updatePortfolio'])->whereNumber('id');
            Route::delete('portfolio/{id}',                [CheckpointReportController::class, 'deletePortfolio'])->whereNumber('id');
            Route::get('class/{classId}',                  [CheckpointReportController::class, 'classReport']);
            Route::get('publications',                     [CheckpointReportController::class, 'publications']);
            Route::post('publish',                         [CheckpointReportController::class, 'publish']);
            // One child's report (and PDF) on the Preschool Progress Report page — which children is checked in the controller.
            Route::get('student/{studentId}',              [CheckpointReportController::class, 'studentReport'])->whereNumber('studentId');
            Route::get('student/{studentId}/pdf',          [CheckpointReportController::class, 'generatePDF'])->whereNumber('studentId');
        });

        // ── SCHOOL ADMINISTRATION ─────────────────────────────────────────
        // school_admin, principal, vice_principal, admin
        Route::middleware(['role:school_admin,principal,vice_principal,admin'])->group(function () {

            // School write
            Route::put('schools/me',         [SchoolController::class, 'updateMySchool']);
            Route::put('schools/{school}',   [SchoolController::class, 'update']);

            // User management (CRUD + roles)
            Route::post('users',                          [UserController::class, 'store']);
            Route::put('users/{user}',                    [UserController::class, 'update']);
            Route::delete('users/{user}',                 [UserController::class, 'destroy']);
            Route::post('users/{user}/activate',          [UserController::class, 'activate']);
            Route::post('users/{user}/suspend',           [UserController::class, 'suspend']);
            Route::post('users/{user}/assign-role',       [UserController::class, 'assignRole']);
            Route::post('users/{user}/remove-role',       [UserController::class, 'removeRole']);
            Route::get('users/{user}/capabilities',       [RoleCapabilityController::class, 'showForUser']);
            Route::put('users/{user}/capabilities',       [RoleCapabilityController::class, 'updateForUser']);
            Route::post('users/bulk-send-credentials',    [UserController::class, 'bulkSendCredentials']);
            // Reset students' passwords and return printable login slips (one student, a selection or a class).
            // Recycle bin (leadership; checked in the controller).
            Route::get('recycle-bin',            [\App\Http\Controllers\RecycleBinController::class, 'index']);
            Route::post('recycle-bin/restore',   [\App\Http\Controllers\RecycleBinController::class, 'restore']);
            Route::delete('recycle-bin',         [\App\Http\Controllers\RecycleBinController::class, 'purge']);
            Route::post('students/login-slips',           [\App\Http\Controllers\LoginSlipController::class, 'generate']);
            Route::get('students/login-slips/people',     [\App\Http\Controllers\LoginSlipController::class, 'people']);
            Route::post('users/{id}/send-credentials',    [UserController::class, 'sendCredentials']);
            Route::post('users/{id}/password',            [UserController::class, 'setPassword'])->whereNumber('id');
            Route::post('users/{id}/profile-picture',     [UserController::class, 'uploadProfilePicture']);
            Route::delete('users/{id}/profile-picture',   [UserController::class, 'deleteProfilePicture']);

            // Settings write
            Route::put('settings',        [SettingController::class, 'update']);
            Route::put('settings/school', [SettingController::class, 'updateSchoolSettings']);
            Route::post('settings/sms/test', [SettingController::class, 'testSms']);

            // Role access matrix (school-configurable capabilities)
            Route::get('role-capabilities', [RoleCapabilityController::class, 'show']);
            Route::put('role-capabilities', [RoleCapabilityController::class, 'update']);

            // Custom permissions — school-defined, beyond the built-in capability list
            Route::get('permissions',              [RoleCapabilityController::class, 'indexPermissions']);
            Route::post('permissions',              [RoleCapabilityController::class, 'storePermission']);
            Route::delete('permissions/{slug}',     [RoleCapabilityController::class, 'destroyPermission']);

            // Timetable bell periods + class grid + reminders
            Route::middleware(['module:academic_management'])->group(function () {
                Route::put('timetable/periods',            [TimetablePeriodController::class, 'sync']);
                Route::put('timetable/reminder-settings',  [TimetablePeriodController::class, 'updateReminderSettings']);
                Route::post('timetable/sync',              [TimetableController::class, 'syncGrid']);
            });

            // Subscription management
            Route::post('subscriptions/create',                    [SubscriptionController::class, 'createSubscription']);
            Route::put('subscriptions/{subscription}/upgrade',     [SubscriptionController::class, 'upgradeSubscription']);
            Route::post('subscriptions/{subscription}/renew',      [SubscriptionController::class, 'renewSubscription']);
            Route::delete('subscriptions/{subscription}/cancel',   [SubscriptionController::class, 'cancelSubscription']);

            // Paid plan checkout (Paystack / Flutterwave)
            Route::get('subscriptions/payments/gateway-config', [SubscriptionController::class, 'paymentGatewayConfig']);
            Route::post('subscriptions/payments/initialize',    [SubscriptionController::class, 'initializePayment']);
            Route::post('subscriptions/payments/verify',        [SubscriptionController::class, 'verifyPayment']);

            // Staff management
            // Bulk actions first, so "bulk-delete" isn't read as a {staff} id.
            Route::post('staff/bulk-delete', [StaffController::class, 'bulkDestroy']);
            Route::post('staff/bulk-status', [StaffController::class, 'bulkStatus']);
            Route::apiResource('staff', StaffController::class);

            // Recruitment: job openings, applicant review, onboarding
            Route::middleware(['module:staff_management'])->prefix('recruitment')->group(function () {
                Route::get('jobs',                    [RecruitmentController::class, 'indexOpenings']);
                Route::post('jobs',                    [RecruitmentController::class, 'storeOpening']);
                Route::get('jobs/{id}',                [RecruitmentController::class, 'showOpening']);
                Route::put('jobs/{id}',                [RecruitmentController::class, 'updateOpening']);
                Route::delete('jobs/{id}',              [RecruitmentController::class, 'destroyOpening']);

                Route::get('applicants',                [RecruitmentController::class, 'indexApplicants']);
                Route::get('applicants/{id}',            [RecruitmentController::class, 'showApplicant']);
                Route::post('applicants/{id}/shortlist', [RecruitmentController::class, 'shortlistApplicant']);
                Route::post('applicants/{id}/offer',     [RecruitmentController::class, 'offerApplicant']);
                Route::post('applicants/{id}/hire',      [RecruitmentController::class, 'hireApplicant']);
                Route::post('applicants/{id}/reject',    [RecruitmentController::class, 'rejectApplicant']);
                Route::post('applicants/{id}/onboard',   [RecruitmentController::class, 'onboard']);
            });

            // Announcements write
            Route::post('announcements',                          [AnnouncementController::class, 'store']);
            Route::put('announcements/{announcement}',            [AnnouncementController::class, 'update']);
            Route::delete('announcements/{announcement}',         [AnnouncementController::class, 'destroy']);
            Route::post('announcements/{announcement}/publish',   [AnnouncementController::class, 'publish']);

            // Stories write + analytics
            Route::post('stories/',          [StoryController::class, 'store']);
            Route::put('stories/{story}',    [StoryController::class, 'update']);
            Route::delete('stories/{story}', [StoryController::class, 'destroy']);
            Route::get('stories/{story}/analytics', [StoryController::class, 'analytics']);

            // Houses + Sports write
            Route::post('houses',                    [HouseController::class, 'store']);
            Route::put('houses/{house}',             [HouseController::class, 'update']);
            Route::delete('houses/{house}',          [HouseController::class, 'destroy']);
            Route::post('houses/{house}/points',     [HouseController::class, 'addPoints']);
            Route::post('sports/activities',         [SportController::class, 'createActivity']);
            Route::put('sports/activities/{id}',     [SportController::class, 'updateActivity']);
            Route::delete('sports/activities/{id}',  [SportController::class, 'deleteActivity']);
            Route::post('sports/teams',              [SportController::class, 'createTeam']);
            Route::post('sports/events',             [SportController::class, 'createEvent']);

            // Achievements write
            Route::post('achievements',              [AchievementController::class, 'store']);
            Route::put('achievements/{achievement}', [AchievementController::class, 'update']);
            Route::delete('achievements/{achievement}',[AchievementController::class, 'destroy']);

            // Library management (admin can also manage books)
            Route::post('library/books',             [LibraryController::class, 'addBook']);
            Route::put('library/books/{id}',         [LibraryController::class, 'updateBook']);
            Route::delete('library/books/{id}',      [LibraryController::class, 'deleteBook']);
            Route::post('library/categories',        [LibraryController::class, 'storeCategory']);
            Route::put('library/categories/{id}',    [LibraryController::class, 'updateCategory']);
            Route::delete('library/categories/{id}', [LibraryController::class, 'deleteCategory']);
            Route::post('library/requests/{id}/approve', [LibraryController::class, 'approveRequest']);
            Route::post('library/requests/{id}/reject', [LibraryController::class, 'rejectRequest']);
            Route::post('library/digital-resources', [LibraryController::class, 'addDigitalResource']);
            Route::post('library/help-resources', [LibraryController::class, 'storeHelpResource']);
            Route::get('library/members',            [LibraryController::class, 'getMembers']);

            // Students write
            Route::middleware(['module:student_management'])->group(function () {
                Route::post('students/bulk-delete',              [StudentController::class, 'bulkDestroy']);
                Route::post('students/bulk-status',              [StudentController::class, 'bulkStatus']);
            });

            // Admissions: cycles, entrance exam, applicant review
            Route::middleware(['module:student_management'])->prefix('admissions')->group(function () {
                Route::get('cycles',                       [AdmissionController::class, 'indexCycles']);
                Route::post('cycles',                       [AdmissionController::class, 'storeCycle']);
                Route::get('cycles/{id}',                   [AdmissionController::class, 'showCycle']);
                Route::put('cycles/{id}',                   [AdmissionController::class, 'updateCycle']);
                Route::delete('cycles/{id}',                [AdmissionController::class, 'destroyCycle']);

                Route::post('cycles/{cycleId}/exam',        [AdmissionController::class, 'storeExam']);
                Route::put('exams/{examId}',                [AdmissionController::class, 'updateExam']);
                Route::post('exams/{examId}/questions',     [AdmissionController::class, 'storeQuestion']);
                Route::put('questions/{questionId}',        [AdmissionController::class, 'updateQuestion']);
                Route::delete('questions/{questionId}',     [AdmissionController::class, 'destroyQuestion']);

                Route::get('applicants',                    [AdmissionController::class, 'indexApplicants']);
                Route::get('applicants/{id}',                [AdmissionController::class, 'showApplicant']);
                Route::get('applicants/{id}/documents/{key}', [AdmissionController::class, 'downloadDocument']);
                Route::post('applicants/{id}/approve',      [AdmissionController::class, 'approveApplicant']);
                Route::post('applicants/{id}/reject',       [AdmissionController::class, 'rejectApplicant']);
                Route::post('applicants/{id}/waitlist',     [AdmissionController::class, 'waitlistApplicant']);
                Route::post('applicants/{id}/enroll',       [AdmissionController::class, 'enroll']);
                Route::get('applicants/{id}/form',          [AdmissionController::class, 'applicationForm']);
                Route::get('applicants/{id}/letter',        [AdmissionController::class, 'admissionLetter']);
                // Onboarding: the school's emails to new families, documents, admission letter
                Route::get('applicants/{id}/onboarding',                 [\App\Http\Controllers\OnboardingController::class, 'timeline']);
                Route::post('applicants/{id}/onboarding/{stepId}/send',  [\App\Http\Controllers\OnboardingController::class, 'sendNow']);
                Route::get('onboarding',                                 [\App\Http\Controllers\OnboardingController::class, 'index']);
                Route::post('onboarding/steps',                          [\App\Http\Controllers\OnboardingController::class, 'storeStep']);
                Route::put('onboarding/steps/{id}',                      [\App\Http\Controllers\OnboardingController::class, 'updateStep']);
                Route::delete('onboarding/steps/{id}',                   [\App\Http\Controllers\OnboardingController::class, 'destroyStep']);
                Route::post('onboarding/steps/{id}/preview',             [\App\Http\Controllers\OnboardingController::class, 'preview']);
                Route::post('onboarding/reset',                          [\App\Http\Controllers\OnboardingController::class, 'reset']);
                Route::put('onboarding/letter',                          [\App\Http\Controllers\OnboardingController::class, 'saveLetter']);
                Route::post('onboarding/documents',                      [\App\Http\Controllers\OnboardingController::class, 'uploadDocument']);
                Route::get('onboarding/documents/{id}',                  [\App\Http\Controllers\OnboardingController::class, 'downloadDocument']);
                Route::delete('onboarding/documents/{id}',               [\App\Http\Controllers\OnboardingController::class, 'destroyDocument']);
            });

            // Teachers write
            Route::middleware(['module:teacher_management'])->group(function () {
                Route::post('teachers',                                       [TeacherController::class, 'store']);
                Route::put('teachers/{teacher}',                              [TeacherController::class, 'update']);
                Route::delete('teachers/{teacher}',                           [TeacherController::class, 'destroy']);
                Route::post('teachers/bulk-delete',                           [TeacherController::class, 'bulkDestroy']);
                Route::post('teachers/bulk-status',                           [TeacherController::class, 'bulkStatus']);
                // Subject assignments (POST = assign, DELETE = remove)
                Route::post('teachers/{teacher}/subjects',                    [TeacherController::class, 'assignSubject']);
                Route::delete('teachers/{teacher}/subjects/{subject}',        [TeacherController::class, 'removeSubject']);
            });

            // Assessment admin (approve/publish results, promotions, bulk report cards)
            Route::middleware(['module:cbt'])->group(function () {
                Route::prefix('assessments')->group(function () {
                    Route::post('results/{resultId}/approve', [ResultController::class, 'approveResult']);
                    Route::post('results/publish',            [ResultController::class, 'publishResults']);
                    // Recall published results (Scores → Recall results).
                    Route::post('results/unpublish',          [ResultController::class, 'unpublishResults']);
                    Route::post('report-cards/bulk-download', [ReportCardController::class, 'bulkDownload']);
                    Route::post('report-cards/{studentId}/{termId}/{academicYearId}/email', [ReportCardController::class, 'emailReportCard']);
                    Route::post('scoreboards/refresh',        [ScoreboardController::class, 'manualRefresh']);
                    Route::prefix('grading-systems')->group(function () {
                        Route::post('/',       [GradingSystemController::class, 'store']);
                        Route::put('/{id}',    [GradingSystemController::class, 'update']);
                        Route::delete('/{id}', [GradingSystemController::class, 'destroy']);
                    });
                    Route::prefix('promotions')->group(function () {
                        Route::get('/',              [PromotionController::class, 'index']);
                        Route::post('/promote',      [PromotionController::class, 'promoteStudent']);
                        Route::post('/bulk-promote', [PromotionController::class, 'bulkPromote']);
                        Route::post('/auto-promote', [PromotionController::class, 'autoPromote']);
                        Route::post('/graduate',     [PromotionController::class, 'graduateStudents']);
                        Route::get('/statistics',    [PromotionController::class, 'getStatistics']);
                        Route::delete('/{id}',       [PromotionController::class, 'destroy']);
                    });
                    Route::delete('assignments/{assignment}', [AssignmentController::class, 'destroy']);
                });
                Route::prefix('results')->group(function () {
                    Route::post('publish',   [ResultController::class, 'publishResults']);
                    Route::post('unpublish', [ResultController::class, 'unpublishResults']);
                });
            });

            // ── Result Configurations (school type-based result templates) ──
            Route::prefix('result-configurations')->group(function () {
                Route::get('/',                      [\App\Http\Controllers\ResultConfigurationController::class, 'index']);
                Route::get('presets',                [\App\Http\Controllers\ResultConfigurationController::class, 'presets']);
                Route::get('for-class/{classId}',    [\App\Http\Controllers\ResultConfigurationController::class, 'forClass']);
                Route::get('{sectionType}/overrides', [\App\Http\Controllers\ResultConfigurationController::class, 'classOverrides']);
                Route::post('/',                     [\App\Http\Controllers\ResultConfigurationController::class, 'store']);
                Route::post('{sectionType}/preset',  [\App\Http\Controllers\ResultConfigurationController::class, 'applyPreset']);
                Route::put('{id}',                   [\App\Http\Controllers\ResultConfigurationController::class, 'update']);
                Route::post('{id}/apply-columns',   [\App\Http\Controllers\ResultConfigurationController::class, 'applyColumns'])->whereNumber('id');
                Route::put('{id}/classes',          [\App\Http\Controllers\ResultConfigurationController::class, 'assignClasses'])->whereNumber('id');
                Route::delete('{id}',                [\App\Http\Controllers\ResultConfigurationController::class, 'destroy']);
                Route::get('{sectionType}',          [\App\Http\Controllers\ResultConfigurationController::class, 'show']);
            });

            // ── Checkpoint / Competency Report Card System ───────────────────
            Route::prefix('checkpoint-report')->group(function () {

                // Grade scale config
                Route::put('configs/{configId}/grade-scale',        [CheckpointReportController::class, 'updateGradeScale']);

                // Domains
                Route::post('configs/{configId}/domains',            [CheckpointReportController::class, 'storeDomain']);
                Route::put('configs/{configId}/domains/{domainId}',  [CheckpointReportController::class, 'updateDomain']);
                Route::delete('configs/{configId}/domains/{domainId}', [CheckpointReportController::class, 'destroyDomain']);

                // Strands (within a domain)
                Route::post('domains/{domainId}/strands',                      [CheckpointReportController::class, 'storeStrand']);
                Route::put('domains/{domainId}/strands/{strandId}',            [CheckpointReportController::class, 'updateStrand']);
                Route::delete('domains/{domainId}/strands/{strandId}',         [CheckpointReportController::class, 'destroyStrand']);

                // Indicators (within a strand)
                Route::post('strands/{strandId}/indicators',                   [CheckpointReportController::class, 'storeIndicator']);
                Route::post('domains/{domainId}/indicators',                   [CheckpointReportController::class, 'storeDomainIndicator']);
                Route::put('strands/{strandId}/indicators/{indicatorId}',      [CheckpointReportController::class, 'updateIndicator']);
                Route::delete('strands/{strandId}/indicators/{indicatorId}',   [CheckpointReportController::class, 'destroyIndicator']);

                // Checkpoints (CP1/CP2/CP3)
                Route::post('configs/{configId}/checkpoints',                  [CheckpointReportController::class, 'storeCheckpoint']);
                Route::put('configs/{configId}/checkpoints/{checkpointId}',    [CheckpointReportController::class, 'updateCheckpoint']);
                Route::delete('configs/{configId}/checkpoints/{checkpointId}', [CheckpointReportController::class, 'destroyCheckpoint']);

            });

            // ── School Signatures (principal / bursar / admin signatories) ──
            // schoolId is passed explicitly so the same routes work from the
            // super-admin context (via /admin/schools/{school}/signatures) as well.
            Route::prefix('schools/{schoolId}/signatures')->group(function () {
                Route::get('/',                    [\App\Http\Controllers\SchoolSignatureController::class, 'index']);
                Route::post('/',                   [\App\Http\Controllers\SchoolSignatureController::class, 'upsert']);
                Route::delete('{signatureId}',     [\App\Http\Controllers\SchoolSignatureController::class, 'delete']);
            });

            // ── Central Question Bank (school-side) ──────────────────────────
            // Schools browse and import from the super-admin-managed central bank.
            Route::prefix('central-question-bank')->group(function () {
                Route::get('subjects',         [\App\Http\Controllers\SchoolQuestionBankController::class, 'subjects']);
                Route::get('questions',        [\App\Http\Controllers\SchoolQuestionBankController::class, 'browse']);
                Route::get('questions/{id}',   [\App\Http\Controllers\SchoolQuestionBankController::class, 'show']);
                Route::post('import',          [\App\Http\Controllers\SchoolQuestionBankController::class, 'importToExam']);
                Route::post('bulk-import',     [\App\Http\Controllers\SchoolQuestionBankController::class, 'bulkImport']);
                Route::get('import-history',   [\App\Http\Controllers\SchoolQuestionBankController::class, 'importHistory']);
            });

            // Reports full (admin also sees financial report)
            Route::get('reports/financial',        [ReportController::class, 'financial']);
            Route::get('{type}/export',            [ReportController::class, 'export']);

            // Bulk operations
            Route::prefix('bulk')->group(function () {
                Route::post('students/register',    [BulkController::class, 'bulkRegisterStudents']);
                Route::post('teachers/register',    [BulkController::class, 'bulkRegisterTeachers']);
                Route::post('staff/create',         [BulkController::class, 'bulkCreateStaff']);
                Route::post('guardians/create',     [BulkController::class, 'bulkCreateGuardians']);
                Route::post('classes/create',       [BulkController::class, 'bulkCreateClasses']);
                Route::post('subjects/create',      [BulkController::class, 'bulkCreateSubjects']);
                Route::post('exams/create',         [BulkController::class, 'bulkCreateExams']);
                Route::post('assignments/create',   [BulkController::class, 'bulkCreateAssignments']);
                Route::post('questions/create',     [BulkController::class, 'bulkCreateQuestions']);
                Route::post('fees/create',          [BulkController::class, 'bulkCreateFees']);
                Route::post('attendance/mark',      [BulkController::class, 'bulkMarkAttendance']);
                Route::post('results/update',       [BulkController::class, 'bulkUpdateResults']);
                Route::post('notifications/send',   [BulkController::class, 'bulkSendNotifications']);
                Route::post('import/csv',           [BulkController::class, 'bulkImportFromCSV']);
                Route::get('operations/{operationId}/status',  [BulkController::class, 'getBulkOperationStatus']);
                Route::delete('operations/{operationId}/cancel',[BulkController::class, 'cancelBulkOperation']);
            });

            // Inventory write (create/edit/delete) — admin tier only. Read access
            // is opened more broadly below, outside this admin-only block.
            Route::middleware(['module:inventory_management'])->group(function () {
                Route::prefix('inventory')->group(function () {
                    Route::apiResource('categories',  InventoryCategoryController::class)->except(['index', 'show']);
                    Route::apiResource('items',       InventoryItemController::class)->except(['index', 'show']);
                    Route::post('transactions/checkout',               [InventoryTransactionController::class, 'checkout']);
                    Route::post('transactions/{transaction}/return',   [InventoryTransactionController::class, 'returnItem']);
                    Route::apiResource('transactions', InventoryTransactionController::class)->except(['index', 'show']);
                });
            });

            // Events write — moved to universal event_management group (teachers can create)
        });

        // Transcript and letter of recommendation: the school's main admin only.
        Route::middleware(['role:school_admin', 'module:student_management'])->group(function () {
            Route::get('students/{id}/transcript', [\App\Http\Controllers\StudentDocumentController::class, 'transcript'])->whereNumber('id');
            Route::get('students/{id}/transcript/sessions', [\App\Http\Controllers\StudentDocumentController::class, 'transcriptSessions'])->whereNumber('id');
            Route::get('students/{id}/recommendation-letter/template', [\App\Http\Controllers\StudentDocumentController::class, 'recommendationTemplate'])->whereNumber('id');
            Route::post('students/{id}/recommendation-letter', [\App\Http\Controllers\StudentDocumentController::class, 'recommendation'])->whereNumber('id');
        });

        // Role Access decides these: each controller method checks its permission (noted on the right),
        // so any member of staff the school grants it to can use it. Registered again here because the
        // admin-only groups above refused everyone else before the permission was looked at (a teacher
        // granted "Edit teacher records", a storekeeper granted "Manage inventory", got Access denied).
        // Results publishing stays admin-only: every teacher holds result.manage for entering results.
        // Laravel keeps the last registration of a method + URI, so these replace the ones above.
        $capabilityStaff = 'school_admin,principal,vice_principal,admin,teacher,class_teacher,subject_teacher,year_tutor,hod,accountant,librarian,nurse,driver,housemaster,staff,caterer,cleaner,security,care_assistant,sen_facilitator,sen_therapist,counsellor';
        Route::middleware(['role:'.$capabilityStaff])->group(function () {
            Route::post('announcements', [\App\Http\Controllers\AnnouncementController::class, 'store']); // communication.send
            Route::put('settings', [\App\Http\Controllers\SettingController::class, 'update']); // settings.manage
            Route::put('settings/school', [\App\Http\Controllers\SettingController::class, 'updateSchoolSettings']); // settings.manage
            Route::post('staff', [\App\Http\Controllers\StaffController::class, 'store']); // staff.manage
            Route::post('staff/bulk-delete', [\App\Http\Controllers\StaffController::class, 'bulkDestroy']); // staff.manage
            Route::post('staff/bulk-status', [\App\Http\Controllers\StaffController::class, 'bulkStatus']); // staff.manage
            Route::match(["PUT", "PATCH"], 'staff/{staff}', [\App\Http\Controllers\StaffController::class, 'update']); // staff.manage
            Route::delete('staff/{staff}', [\App\Http\Controllers\StaffController::class, 'destroy']); // staff.manage
            Route::post('students/login-slips', [\App\Http\Controllers\LoginSlipController::class, 'generate']); // user.manage
            Route::get('students/login-slips/people', [\App\Http\Controllers\LoginSlipController::class, 'people']); // user.manage
            Route::post('users', [\App\Http\Controllers\UserController::class, 'store']); // user.manage
            Route::post('users/bulk-send-credentials', [\App\Http\Controllers\UserController::class, 'bulkSendCredentials']); // user.manage
            Route::post('users/{id}/send-credentials', [\App\Http\Controllers\UserController::class, 'sendCredentials']); // user.manage
            Route::put('users/{user}', [\App\Http\Controllers\UserController::class, 'update']); // user.manage
            Route::delete('users/{user}', [\App\Http\Controllers\UserController::class, 'destroy']); // user.manage
            Route::post('users/{user}/activate', [\App\Http\Controllers\UserController::class, 'activate']); // user.manage
            Route::post('users/{user}/assign-role', [\App\Http\Controllers\UserController::class, 'assignRole']); // user.manage
            Route::post('users/{user}/remove-role', [\App\Http\Controllers\UserController::class, 'removeRole']); // user.manage
            Route::post('users/{user}/suspend', [\App\Http\Controllers\UserController::class, 'suspend']); // user.manage
        });
        Route::middleware(['role:'.$capabilityStaff, 'module:inventory_management'])->group(function () {
            Route::post('inventory/categories', [\App\Http\Controllers\InventoryCategoryController::class, 'store']); // inventory.manage
            Route::match(["PUT", "PATCH"], 'inventory/categories/{category}', [\App\Http\Controllers\InventoryCategoryController::class, 'update']); // inventory.manage
            Route::delete('inventory/categories/{category}', [\App\Http\Controllers\InventoryCategoryController::class, 'destroy']); // inventory.manage
            Route::post('inventory/items', [\App\Http\Controllers\InventoryItemController::class, 'store']); // inventory.manage
            Route::match(["PUT", "PATCH"], 'inventory/items/{item}', [\App\Http\Controllers\InventoryItemController::class, 'update']); // inventory.manage
            Route::delete('inventory/items/{item}', [\App\Http\Controllers\InventoryItemController::class, 'destroy']); // inventory.manage
            Route::post('inventory/transactions', [\App\Http\Controllers\InventoryTransactionController::class, 'store']); // inventory.manage
            Route::post('inventory/transactions/checkout', [\App\Http\Controllers\InventoryTransactionController::class, 'checkout']); // inventory.manage
            Route::match(["PUT", "PATCH"], 'inventory/transactions/{transaction}', [\App\Http\Controllers\InventoryTransactionController::class, 'update']); // inventory.manage
            Route::delete('inventory/transactions/{transaction}', [\App\Http\Controllers\InventoryTransactionController::class, 'destroy']); // inventory.manage
            Route::post('inventory/transactions/{transaction}/return', [\App\Http\Controllers\InventoryTransactionController::class, 'returnItem']); // inventory.manage
        });
        Route::middleware(['role:'.$capabilityStaff, 'module:student_management'])->group(function () {
            Route::post('students/bulk-delete', [\App\Http\Controllers\StudentController::class, 'bulkDestroy']); // student.delete
            Route::post('students/bulk-status', [\App\Http\Controllers\StudentController::class, 'bulkStatus']); // student.update
        });
        Route::middleware(['role:'.$capabilityStaff, 'module:teacher_management'])->group(function () {
            Route::post('teachers/bulk-delete', [\App\Http\Controllers\TeacherController::class, 'bulkDestroy']); // teacher.delete
            Route::post('teachers/bulk-status', [\App\Http\Controllers\TeacherController::class, 'bulkStatus']); // teacher.update
            Route::put('teachers/{teacher}', [\App\Http\Controllers\TeacherController::class, 'update']); // teacher.update
            Route::delete('teachers/{teacher}', [\App\Http\Controllers\TeacherController::class, 'destroy']); // teacher.delete
        });

        // Enrolling a student — whoever Role Access grants `student.create` (leadership always; a class
        // teacher once granted). It used to sit in the admin-only block, so a granted teacher still got
        // "Access denied". StudentController::store also keeps a teacher to their own classes.
        Route::middleware(['module:student_management', 'capability:student.create'])->group(function () {
            Route::post('students',                          [StudentController::class, 'store']);
            Route::post('students/generate-admission-number',[StudentController::class, 'generateAdmissionNumber']);
            Route::post('students/generate-credentials',     [StudentController::class, 'generateCredentials']);
        });

        // Academic write — gated by the `academic.manage` capability instead of a
        // static role list, so school leadership (always granted) keeps access
        // while a specific class/subject teacher can be individually granted this
        // via Users → Permissions without needing a role change.
        Route::middleware(['module:academic_management', 'capability:academic.manage'])->group(function () {
            Route::apiResource('academic-years', AcademicYearController::class)->except(['index','show']);
            Route::apiResource('terms',          TermController::class)->except(['index','show']);
            Route::apiResource('departments',    DepartmentController::class)->except(['index','show']);
            Route::apiResource('class-levels',   ClassLevelController::class)->except(['index','show']);
            Route::apiResource('classes',        ClassController::class)->except(['index','show']);
            Route::apiResource('subjects',       SubjectController::class)->except(['index','show']);
            // Subject enrollment
            Route::get('subjects/{subject}/students',              [SubjectController::class, 'enrolledStudents']);
            Route::post('subjects/{subject}/enroll',               [SubjectController::class, 'enroll']);
            Route::delete('subjects/{subject}/students/{studentId}',[SubjectController::class, 'unenroll']);
            Route::apiResource('arms',           ArmController::class)->except(['index','show']);
            Route::post('arms/assign-to-class',  [ArmController::class, 'assignToClass']);
            Route::post('arms/remove-from-class',[ArmController::class, 'removeFromClass']);
        });

        // Hostel write (create/edit/delete) — admin tier + housemaster, who runs
        // boarding day-to-day. Read access is opened more broadly below.
        Route::middleware(['role:school_admin,principal,vice_principal,admin,housemaster', 'module:hostel_management'])->group(function () {
            Route::prefix('hostel')->group(function () {
                Route::apiResource('rooms',       HostelRoomController::class)->except(['index', 'show']);
                Route::post('allocations/{id}/vacate', [HostelAllocationController::class, 'vacate']);
                Route::apiResource('allocations', HostelAllocationController::class)->except(['index', 'show']);
                Route::apiResource('maintenance', HostelMaintenanceController::class);
            });
        });

        // Hostel read — admin/housemaster tier plus cleaning staff, who need to
        // see room assignments (not edit them).
        Route::middleware(['role:school_admin,principal,vice_principal,admin,housemaster,cleaner', 'module:hostel_management'])->group(function () {
            Route::get('hostel/rooms',            [HostelRoomController::class, 'index']);
            Route::get('hostel/rooms/{room}',     [HostelRoomController::class, 'show']);
            Route::get('hostel/allocations',      [HostelAllocationController::class, 'index']);
        });

        // Inventory read — admin tier plus specialist/operational staff who
        // consume or track supplies (books, medical stock, vehicle parts,
        // cleaning/catering supplies); only admin tier can create/edit/delete
        // (enforced above).
        Route::middleware(['role:school_admin,principal,vice_principal,admin,librarian,nurse,driver,cleaner,caterer', 'module:inventory_management'])->group(function () {
            Route::get('inventory/categories',       [InventoryCategoryController::class, 'index']);
            Route::get('inventory/categories/{category}', [InventoryCategoryController::class, 'show']);
            Route::get('inventory/items',            [InventoryItemController::class, 'index']);
            Route::get('inventory/items/{item}',     [InventoryItemController::class, 'show']);
            Route::get('inventory/transactions',     [InventoryTransactionController::class, 'index']);
        });

        // ── FINANCE ───────────────────────────────────────────────────────
        // school_admin, principal, accountant, admin
        Route::middleware(['role:school_admin,principal,accountant,admin', 'module:fee_management'])->group(function () {
            Route::prefix('financial')->group(function () {
                Route::get('fees/structure',            [FeeController::class, 'getFeeStructure']);
                Route::post('fees/structure',           [FeeController::class, 'createFeeStructure']);
                Route::get('fees/structure/{id}',       [FeeController::class, 'showFeeStructure']);
                Route::put('fees/structure/{id}',       [FeeController::class, 'updateFeeStructure']);
                Route::delete('fees/structure/{id}',    [FeeController::class, 'destroyFeeStructure']);
                Route::post('bulk-delete',             [\App\Http\Controllers\FinanceCleanupController::class, 'destroy']);
                Route::get('fees/import-template',     [FeeController::class, 'importTemplate']);
                Route::post('fees/import',             [FeeController::class, 'import']);
                Route::post('fees/import-preview',     [FeeController::class, 'importPreview']);
                Route::post('fees/{fee}/pay',          [FeeController::class, 'pay']);
                Route::post('fees/{fee}/adjust',       [FeeController::class, 'adjust']);
                Route::delete('fees/{fee}/adjust/{item}', [FeeController::class, 'removeAdjustment']);
                Route::post('fees/{fee}/send-invoice', [FeeController::class, 'sendFeeInvoice']);
                Route::get('summary',                  [FeeController::class, 'summary']);
                Route::get('fees/breakdown',           [FeeController::class, 'feeBreakdown']);
                // Fee split: one invoice line, its parts in the school's books (and as a spreadsheet).
                Route::get('fee-splits',               [\App\Http\Controllers\FeeSplitController::class, 'index']);
                Route::put('fee-splits',               [\App\Http\Controllers\FeeSplitController::class, 'update']);
                Route::get('reports/fee-split',        [\App\Http\Controllers\FeeSplitController::class, 'report']);
                Route::get('revenue-chart',            [FeeController::class, 'revenueChart']);
                Route::get('fee-types',                [FeeController::class, 'feeTypes']);
                Route::apiResource('fees',             FeeController::class);
                // Online (PayHub) fee payments — list + re-check pending ones. Before the
                // payments resource, or its payments/{payment} catches "online".
                Route::get('payments/online',         [OnlineFeePaymentController::class, 'index']);
                Route::post('payments/online/refresh', [OnlineFeePaymentController::class, 'refresh']);
                // Numeric ids only, or payments/{payment} (staff-only) swallows the parents' payments/gateway-config.
                Route::apiResource('payments',         PaymentController::class)->where(['payment' => '[0-9]+']);
                Route::get('payments/receipt/{id}',       [PaymentController::class, 'getReceipt']);
                Route::apiResource('expenses',         ExpenseController::class);
                // Payroll is its own module (Super admin → Schools → Module & Feature Access).
                Route::middleware(['module:payroll_management'])->group(function () {
                    // Before the resource, or payroll/{payroll} catches these.
                    Route::get('payroll/import-template',  [PayrollController::class, 'importTemplate']);
                    Route::post('payroll/import',          [PayrollController::class, 'import']);
                    Route::post('payroll/import-preview',  [PayrollController::class, 'importPreview']);
                    Route::get('payroll/{id}/history',     [PayrollController::class, 'history'])->whereNumber('id');
                    Route::get('payroll-history',          [PayrollController::class, 'history']);
                    Route::get('payroll-lines',            [PayrollController::class, 'lineSettings']);
                    Route::put('payroll-lines',            [PayrollController::class, 'saveLineSettings']);
                    Route::apiResource('payroll', PayrollController::class);
                });

                // ── Invoices ──────────────────────────────────────────────────
                Route::apiResource('invoices', \App\Http\Controllers\InvoiceController::class)
                    ->except(['create', 'edit']);
                Route::post('invoices/{id}/cancel',  [\App\Http\Controllers\InvoiceController::class, 'cancel']);
                Route::get('recurring-invoices',              [\App\Http\Controllers\RecurringInvoiceController::class, 'index']);
                Route::post('recurring-invoices',             [\App\Http\Controllers\RecurringInvoiceController::class, 'store']);
                Route::put('recurring-invoices/{id}',         [\App\Http\Controllers\RecurringInvoiceController::class, 'update'])->whereNumber('id');
                Route::delete('recurring-invoices/{id}',      [\App\Http\Controllers\RecurringInvoiceController::class, 'destroy'])->whereNumber('id');
                Route::post('recurring-invoices/{id}/run',    [\App\Http\Controllers\RecurringInvoiceController::class, 'run'])->whereNumber('id');
                Route::get('invoices/{id}/print',    [\App\Http\Controllers\InvoiceController::class, 'printInvoice']);

                // ── Bank accounts (where the school receives fee payments) ─────
                Route::get('bank-accounts',          [\App\Http\Controllers\SchoolBankAccountController::class, 'index']);
                Route::post('bank-accounts',         [\App\Http\Controllers\SchoolBankAccountController::class, 'store']);
                Route::put('bank-accounts/{id}',     [\App\Http\Controllers\SchoolBankAccountController::class, 'update']);
                Route::delete('bank-accounts/{id}',  [\App\Http\Controllers\SchoolBankAccountController::class, 'destroy']);
                Route::get('invoice-settings',       [\App\Http\Controllers\SchoolBankAccountController::class, 'invoiceSettings']);

                // ── PayHub (online fee collection + payouts) ──────────────────
                Route::get('payhub',                 [\App\Http\Controllers\PayHubAccountController::class, 'show']);
                Route::post('payhub/connect',        [\App\Http\Controllers\PayHubAccountController::class, 'connect']);
                Route::post('payhub/login-link',     [\App\Http\Controllers\PayHubAccountController::class, 'loginLink']);
                Route::put('invoice-settings',       [\App\Http\Controllers\SchoolBankAccountController::class, 'updateInvoiceSettings']);

                // ── Fee reminders ────────────────────────────────────────────
                Route::post('fees/remind-bulk',      [FeeController::class, 'remindBulk']);
                Route::post('fees/{fee}/remind',     [FeeController::class, 'remind']);
            });
        });

        // fees/student/{id}, payments/student/{id} and fees/voucher/{id} used
        // to be registered twice — once here for student/guardian/parent
        // self-service, once above for staff — with the exact same
        // method+URI. Laravel's route collection keys on method+URI, so the
        // second registration silently replaced the first rather than both
        // being reachable: whichever of these two groups runs later in the
        // file wins for ALL callers, and since this self-service group was
        // last, staff calling any of these three 404'd/403'd outright.
        // Confirmed live 2026-09-11: a school_admin token got "Access
        // denied. Required role(s): student, guardian, parent" from
        // GET fees/student/{id}. Registered once here instead with both
        // role lists combined — all three controller methods already scope
        // internally (studentWithinScope()/ownership checks), so a
        // student/guardian still can't see another student's data.
        Route::middleware(['role:school_admin,principal,accountant,admin,student,guardian,parent', 'module:fee_management'])->prefix('financial')->group(function () {
            Route::get('fees/student/{student_id}', [FeeController::class, 'getStudentFees']);
            Route::get('payments/student/{student_id}', [PaymentController::class, 'getStudentPayments']);
            Route::get('fees/voucher/{studentId}', [FeeController::class, 'feeVoucher']);
            Route::get('fees/{fee}/invoice', [FeeController::class, 'printFeeInvoice'])->whereNumber('fee');
            // Receipts: staff and the payer's family (scoped in the controller). It was also
            // registered in the parent-only group below, which replaced the staff route → 403 for admins.
            Route::get('payments/receipt/{id}/print', [PaymentController::class, 'printReceipt']);
        });

        // Student / parent online Paystack self-service (responses kept under ~5s)
        Route::middleware(['role:student,guardian,parent', 'module:fee_management'])->prefix('financial')->group(function () {
            Route::get('payments/gateway-config', [OnlineFeePaymentController::class, 'gatewayConfig']);
            Route::get('payments/online/quote', [OnlineFeePaymentController::class, 'quote']);
            Route::post('payments/online/initialize', [OnlineFeePaymentController::class, 'initialize']);
            Route::post('payments/online/verify', [OnlineFeePaymentController::class, 'verify']);
        });

        // ── LIBRARY MANAGEMENT ────────────────────────────────────────────
        // Registering these same method+URI pairs in the admin-tier block
        // above (line ~847) would do nothing — Laravel's route collection is
        // keyed by method+URI, so this later registration replaces that one
        // rather than adding to it. Widen the role list here instead, which
        // is what "admin covered above" already assumed was happening.
        Route::middleware(['role:school_admin,principal,vice_principal,admin,librarian'])->group(function () {
            Route::post('library/books',             [LibraryController::class, 'addBook']);
            Route::put('library/books/{id}',         [LibraryController::class, 'updateBook']);
            Route::delete('library/books/{id}',      [LibraryController::class, 'deleteBook']);
            Route::post('library/categories',        [LibraryController::class, 'storeCategory']);
            Route::put('library/categories/{id}',    [LibraryController::class, 'updateCategory']);
            Route::delete('library/categories/{id}', [LibraryController::class, 'deleteCategory']);
            Route::post('library/requests/{id}/approve', [LibraryController::class, 'approveRequest']);
            Route::post('library/requests/{id}/reject', [LibraryController::class, 'rejectRequest']);
            Route::post('library/digital-resources', [LibraryController::class, 'addDigitalResource']);
            Route::post('library/help-resources', [LibraryController::class, 'storeHelpResource']);
            Route::get('library/members',            [LibraryController::class, 'getMembers']);
        });

        // ── HEALTH MANAGEMENT ─────────────────────────────────────────────
        Route::middleware(['role:school_admin,principal,vice_principal,admin,nurse,caterer', 'module:health_management'])->group(function () {
            Route::prefix('health')->group(function () {
                Route::apiResource('records',      HealthRecordController::class);
                Route::apiResource('appointments', HealthAppointmentController::class);
                Route::apiResource('medications',  MedicationController::class);
            });
        });

        // ── TRANSPORT ─────────────────────────────────────────────────────
        Route::middleware(['role:school_admin,principal,admin,driver,security', 'module:transport_management'])->group(function () {
            Route::prefix('transport')->group(function () {
                Route::apiResource('vehicles',  VehicleController::class);
                Route::apiResource('drivers',   DriverController::class);
                Route::apiResource('routes',    TransportRouteController::class);
                Route::get('routes/{route}/students',   [TransportRouteController::class, 'getStudents']);
                Route::post('routes/{route}/students',  [TransportRouteController::class, 'assignStudent']);
                Route::delete('routes/{route}/students',[TransportRouteController::class, 'removeStudent']);
                Route::post('secure-pickup/verify',     [SecurePickupController::class, 'verify']);
                Route::apiResource('secure-pickup',     SecurePickupController::class);

                // Trip management (driver logs; admin views all)
                Route::get('trips',                    [\App\Http\Controllers\TransportTripController::class, 'index']);
                Route::post('trips',                   [\App\Http\Controllers\TransportTripController::class, 'store']);
                Route::get('trips/{trip}',             [\App\Http\Controllers\TransportTripController::class, 'show']);
                Route::put('trips/{trip}',             [\App\Http\Controllers\TransportTripController::class, 'update']);
                Route::post('trips/{trip}/start',      [\App\Http\Controllers\TransportTripController::class, 'start']);
                Route::post('trips/{trip}/complete',   [\App\Http\Controllers\TransportTripController::class, 'complete']);
                Route::post('trips/{trip}/attendance', [\App\Http\Controllers\TransportTripController::class, 'recordAttendance']);
                Route::get('trips/{trip}/attendance',  [\App\Http\Controllers\TransportTripController::class, 'getAttendance']);

                Route::get('driver/shift',             [\App\Http\Controllers\DriverTransportController::class, 'shift']);
                Route::post('driver/clock-in',         [\App\Http\Controllers\DriverTransportController::class, 'clockIn']);
                Route::post('driver/location',         [\App\Http\Controllers\DriverTransportController::class, 'updateLocation']);
                Route::post('driver/stop-alert',       [\App\Http\Controllers\DriverTransportController::class, 'stopAlert']);
            });
        });

        // ── SECURITY ──────────────────────────────────────────────────────
        Route::middleware(['role:school_admin,principal,admin,security'])->group(function () {
            Route::prefix('security')->group(function () {
                Route::get('visitors',               [\App\Http\Controllers\SecurityController::class, 'visitorIndex']);
                Route::post('visitors',              [\App\Http\Controllers\SecurityController::class, 'visitorStore']);
                Route::put('visitors/{id}',          [\App\Http\Controllers\SecurityController::class, 'visitorUpdate']);
                Route::post('visitors/{id}/exit',    [\App\Http\Controllers\SecurityController::class, 'visitorExit']);

                Route::get('gate-passes',            [\App\Http\Controllers\SecurityController::class, 'gatePassIndex']);
                Route::post('gate-passes',           [\App\Http\Controllers\SecurityController::class, 'gatePassStore']);
                Route::post('gate-passes/{id}/use',  [\App\Http\Controllers\SecurityController::class, 'gatePassUse']);

                Route::get('incidents',              [\App\Http\Controllers\SecurityController::class, 'incidentIndex']);
                Route::post('incidents',             [\App\Http\Controllers\SecurityController::class, 'incidentStore']);
                Route::put('incidents/{id}',         [\App\Http\Controllers\SecurityController::class, 'incidentUpdate']);
                Route::post('incidents/{id}/resolve',[\App\Http\Controllers\SecurityController::class, 'incidentResolve']);

                Route::get('access-logs',            [\App\Http\Controllers\SecurityController::class, 'accessLogIndex']);
                Route::post('access-logs',           [\App\Http\Controllers\SecurityController::class, 'accessLogStore']);
                Route::get('student-lookup',        [\App\Http\Controllers\SecurityController::class, 'studentLookup']);
            });
        });
    });
});

// Super Admin Analytics (outside tenant middleware, inside v1 prefix)
Route::prefix('v1')->middleware(['auth:sanctum', 'role:super_admin'])->group(function () {
    Route::prefix('super-admin')->group(function () {
        Route::get('analytics', [DashboardController::class, 'superAdmin']);
        Route::get('database', function () {
            return response()->json([
                'status' => 'healthy',
                'connections' => [
                    'main' => config('database.connections.mysql.database'),
                    'tenants' => \App\Models\Tenant::count()
                ]
            ]);
        });
        Route::get('security', function () {
            return response()->json([
                'security_logs' => [],
                'active_sessions' => 0,
                'failed_logins' => 0
            ]);
        });
    });
});
