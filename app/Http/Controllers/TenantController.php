<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Services\TenantService;
use App\Jobs\CreateSchoolJob;
use App\Jobs\MigrateTenantJob;
use App\Jobs\ProvisionTenantJob;
use App\Jobs\SendEmailJob;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class TenantController extends Controller
{
    protected $tenantService;

    public function __construct(TenantService $tenantService)
    {
        $this->tenantService = $tenantService;
    }

    /**
     * Create a new tenant
     */
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'domain' => 'nullable|string|max:255',
            'subdomain' => 'required|string|max:255|unique:tenants,subdomain',
            'plan_id' => 'nullable|exists:'.\App\Models\Plan::class.',id',
            'school' => 'required|array',
            'school.name' => 'required|string|max:255',
            'school.address' => 'nullable|string',
            'school.phone' => 'nullable|string|max:20',
            'school.email' => 'nullable|email|max:255',
            'school.website' => 'nullable|url|max:255',
            'school.admin_name' => 'nullable|string|max:255',
            'school.admin_email' => 'nullable|email|max:255|unique:users,email',
            'school.admin_password' => 'nullable|string|min:8',
            'settings' => 'nullable|array',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors()
            ], 422);
        }

        try {
            $result = $this->tenantService->createTenant($request->all());
            $tenant = $result['tenant'];

            return response()->json([
                'message' => 'Tenant provisioning started. The school database is being set up in the background. Login credentials will be emailed to the admin once ready.',
                'tenant'  => $tenant,
                'status'  => 'provisioning',
            ], 201);

        } catch (\Exception $e) {
            return response()->json([
                'error'   => 'Failed to create tenant',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get tenant by subdomain
     */
    public function getBySubdomain(string $subdomain): JsonResponse
    {
        $tenant = $this->tenantService->getTenantBySubdomain($subdomain);

        if (!$tenant) {
            return response()->json([
                'error' => 'Tenant not found'
            ], 404);
        }

        return response()->json([
            'tenant' => $tenant,
            'schools' => $tenant->schools
        ]);
    }

    /**
     * Verify if tenant exists (public endpoint, no auth required)
     */
    public function verify(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'subdomain' => 'nullable|string|max:255',
            'domain' => 'nullable|string|max:255',
            'tenant_id' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors()
            ], 422);
        }

        $tenant = null;

        if ($request->has('subdomain')) {
            $tenant = Tenant::where('subdomain', $request->subdomain)->first();
        } elseif ($request->has('domain')) {
            $tenant = Tenant::where('domain', $request->domain)->first();
        } elseif ($request->has('tenant_id')) {
            $tenant = Tenant::find($request->tenant_id);
        } else {
            return response()->json([
                'error' => 'Validation failed',
                'message' => 'Please provide subdomain, domain, or tenant_id'
            ], 422);
        }

        if (!$tenant) {
            return response()->json([
                'exists' => false,
                'message' => 'Tenant not found'
            ], 200);
        }

        return response()->json([
            'exists' => true,
            'tenant_id' => $tenant->id,
            'name' => $tenant->name,
            'subdomain' => $tenant->subdomain,
            'domain' => $tenant->domain,
            'status' => $tenant->status,
        ], 200);
    }

    /**
     * Get tenant statistics
     */
    public function stats(Tenant $tenant): JsonResponse
    {
        // Always verify the database physically exists before attempting to connect.
        // A tenant can be flagged 'active' but have a missing database (provisioning
        // race, manual drop, or a failed reprovision) — in that case the standard
        // status guard would pass but the first SQL query would throw 1049.
        $dbName   = $tenant->database_name;
        $dbExists = false;

        if ($dbName) {
            $result   = DB::select(
                'SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?',
                [$dbName]
            );
            $dbExists = !empty($result);
        }

        if (!$dbExists) {
            return response()->json([
                'tenant' => [
                    'id'       => $tenant->id,
                    'name'     => $tenant->name,
                    'status'   => $tenant->status,
                    'database' => $dbName,
                ],
                'stats'   => null,
                'error'   => 'Tenant database does not exist. Use re-provision to recreate it.',
                'actions' => ['reprovision', 'delete'],
            ], 422);
        }

        if ($tenant->status !== 'active') {
            return response()->json([
                'error'  => 'Tenant database is not available',
                'status' => $tenant->status,
            ], 422);
        }

        try {
            $stats = $this->tenantService->getTenantStats($tenant);

            return response()->json([
                'stats' => $stats
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'error'   => 'Failed to get tenant statistics',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Show a single tenant
     */
    public function show(Tenant $tenant): JsonResponse
    {
        // schools() is a central-DB relationship so loadCount is always safe,
        // but wrap defensively in case a model observer touches the tenant DB.
        try {
            $tenant->loadCount('schools');
        } catch (\Throwable $e) {
            Log::warning('show: loadCount(schools) failed', [
                'tenant_id' => $tenant->id,
                'error'     => $e->getMessage(),
            ]);
        }

        // Surface whether the DB physically exists so the frontend can show the
        // correct action buttons (reprovision / delete) for broken tenants.
        $dbName   = $tenant->database_name;
        $dbExists = false;
        if ($dbName) {
            $result   = DB::select(
                'SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?',
                [$dbName]
            );
            $dbExists = !empty($result);
        }

        return response()->json([
            'tenant'        => $tenant,
            'schools_count' => $tenant->schools_count ?? 0,
            'db_exists'     => $dbExists,
        ]);
    }

    /**
     * Update tenant
     */
    public function update(Request $request, Tenant $tenant): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|string|max:255',
            'domain' => 'nullable|string|max:255',
            'subdomain' => 'sometimes|string|max:255|unique:tenants,subdomain,' . $tenant->id,
            'status' => 'sometimes|in:active,inactive,suspended',
            'settings' => 'nullable|array',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors()
            ], 422);
        }

        try {
            $oldName = $tenant->name;
            $tenant->update($request->only(['name', 'domain', 'subdomain', 'status', 'settings']));

            // The school's own name (report cards, messages, the portal) follows the super admin's
            // rename — it used to change only here, in the tenant list.
            $renamed = null;
            if ($request->filled('name') && trim((string) $request->name) !== (string) $oldName) {
                $renamed = $this->renameSchool($tenant, trim((string) $request->name));
            }

            return response()->json([
                'message' => 'Tenant updated successfully' . ($renamed === false ? ' (the school\'s own name could not be changed — open the school to check)' : ''),
                'tenant' => $tenant
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Failed to update tenant',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /** Rename the school inside its own database and in the central schools list. */
    private function renameSchool(Tenant $tenant, string $name): bool
    {
        try {
            \App\Models\School::on('mysql')->where('tenant_id', $tenant->id)->update(['name' => $name]);
            tenancy()->initialize($tenant);
            DB::connection('tenant')->table('schools')->update(['name' => $name, 'updated_at' => now()]);
            tenancy()->end();
            // Short-lived caches catch up within a minute; the public landing page is cleared now.
            if ($tenant->subdomain) {
                \Illuminate\Support\Facades\Cache::forget("landing_page:{$tenant->subdomain}");
            }

            return true;
        } catch (\Throwable $e) {
            try { tenancy()->end(); } catch (\Throwable $ignored) {}
            report($e);

            return false;
        }
    }

    /**
     * Delete tenant
     */
    public function destroy(Tenant $tenant): JsonResponse
    {
        try {
            $this->tenantService->deleteTenant($tenant);

            return response()->json([
                'message' => 'Tenant deleted successfully'
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Failed to delete tenant',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get provisioning status, DB existence, and pending migrations for a tenant.
     */
    public function provisionStatus(Tenant $tenant): JsonResponse
    {
        $dbName   = $tenant->database_name;
        $dbExists = false;
        $pendingMigrations = null;

        if ($dbName) {
            $result   = DB::select(
                'SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?',
                [$dbName]
            );
            $dbExists = !empty($result);
        }

        if ($dbExists) {
            try {
                tenancy()->initialize($tenant);
                $migrator = app('migrator');

                if ($migrator->repositoryExists()) {
                    $ran          = $migrator->getRepository()->getRan();
                    $files        = $migrator->getMigrationFiles(database_path('migrations/tenant'));
                    $pending      = array_diff(array_keys($files), $ran);
                    $pendingMigrations = count($pending);
                }

                tenancy()->end();
            } catch (\Throwable $e) {
                try { tenancy()->end(); } catch (\Throwable $ignored) {}
                Log::warning('provisionStatus migration check failed', [
                    'tenant_id' => $tenant->id,
                    'error'     => $e->getMessage(),
                ]);
            }
        }

        return response()->json([
            'tenant_status'      => $tenant->status,
            'db_exists'          => $dbExists,
            'db_name'            => $dbName,
            'pending_migrations' => $pendingMigrations,
        ]);
    }

    /**
     * Re-provision a failed or stuck tenant (drops orphaned DB, resets status, re-dispatches job).
     * Optionally accepts updated school data (admin_name, admin_email, phone, address).
     *
     * Also handles the edge case where a tenant is marked 'active' but its database
     * no longer exists (race condition, manual drop, or failed reprovision).
     */
    public function reprovision(Request $request, Tenant $tenant): JsonResponse
    {
        // Check whether the database physically exists so we can unlock re-provisioning
        // even when the status column didn't update correctly after a failure.
        $dbName   = $tenant->database_name;
        $dbExists = $dbName && !empty(
            DB::select(
                'SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?',
                [$dbName]
            )
        );

        // Allow if status is failed/provisioning OR if status is active but DB is gone.
        $statusAllowed = in_array($tenant->status, ['failed', 'provisioning'], true);
        $forceAllowed  = !$dbExists; // DB missing — must re-provision regardless of status

        if (!$statusAllowed && !$forceAllowed) {
            return response()->json([
                'error' => 'Tenant is active and its database exists. Re-provision is only allowed for failed, provisioning, or database-missing tenants.',
            ], 422);
        }

        // Drop orphaned DB if one was created previously
        if ($tenant->database_name) {
            $this->tenantService->dropDatabaseSafe($tenant->database_name);
        }

        // Generate a fresh DB name so there's no collision
        $newDbName = now()->format('YmdHis') . '_' . Str::slug($tenant->name, '_');

        // Merge any updated school data from the request into stored settings
        $settings   = $tenant->settings ?? [];
        $schoolData = $settings['pending_school_data'] ?? ['name' => $tenant->name];

        $overrides = $request->only(['admin_name', 'admin_email', 'phone', 'address', 'name']);
        if (!empty(array_filter($overrides))) {
            $schoolData = array_merge($schoolData, array_filter($overrides));
        }

        $tenant->update([
            'status'        => 'provisioning',
            'database_name' => $newDbName,
            'settings'      => array_merge($settings, ['pending_school_data' => $schoolData]),
        ]);

        ProvisionTenantJob::dispatch($tenant->id, $schoolData)
            ->onQueue('tenant-provisioning');

        return response()->json([
            'message' => 'Re-provisioning started in the background',
            'status'  => 'provisioning',
        ]);
    }

    /**
     * Reset the admin password and resend the welcome email.
     * Original password is unrecoverable (hashed) so we generate a fresh one.
     */
    public function resendWelcome(Request $request, Tenant $tenant): JsonResponse
    {
        if ($tenant->status !== 'active') {
            return response()->json(['error' => 'Tenant must be active to resend welcome email'], 422);
        }

        $overrideEmail = $request->input('override_email');
        if ($overrideEmail && !filter_var($overrideEmail, FILTER_VALIDATE_EMAIL)) {
            return response()->json(['error' => 'Invalid override email address'], 422);
        }

        try {
            tenancy()->initialize($tenant);

            $admin = \App\Models\User::where('role', 'school_admin')
                ->orWhere('role', 'admin')
                ->orderBy('created_at')
                ->first();

            if (!$admin) {
                tenancy()->end();
                return response()->json(['error' => 'No admin user found in tenant database'], 404);
            }

            // Generate a new password (original is hashed and unrecoverable)
            $newPassword = $this->tenantService->generateDefaultPassword();
            $admin->update(['password' => \Illuminate\Support\Facades\Hash::make($newPassword)]);

            $adminEmail = $admin->email;
            $adminName  = $admin->name;

            tenancy()->end();

            // Get school name from central DB
            $school = \App\Models\School::on('mysql')->where('tenant_id', $tenant->id)->first();
            $schoolName = $school?->name ?? $tenant->name;

            // Send to override email if provided, otherwise send to admin's login email
            $sendTo = $overrideEmail ?? $adminEmail;

            $this->tenantService->dispatchWelcomeEmail(
                $sendTo,
                $newPassword,
                $adminName,
                $schoolName,
                $tenant->subdomain,
            );

            return response()->json([
                'message'        => 'Welcome email queued — a new password has been set and sent to ' . $sendTo,
                'admin_email'    => $adminEmail,
                'sent_to'        => $sendTo,
                'new_password'   => $newPassword,   // plaintext — only shown here once; store securely
                'login_hint'     => 'POST /api/v1/auth/login with subdomain: ' . $tenant->subdomain,
            ]);

        } catch (\Throwable $e) {
            try { tenancy()->end(); } catch (\Throwable $ignored) {}
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Sync the school record from the tenant DB into the central schools table.
     * Useful when provisioning succeeded but the central mirror was skipped.
     */
    public function syncSchool(Tenant $tenant): JsonResponse
    {
        if ($tenant->status !== 'active') {
            return response()->json(['error' => 'Tenant must be active to sync school'], 422);
        }

        try {
            tenancy()->initialize($tenant);
            // Use the explicit tenant connection to avoid any default-connection ambiguity
            $row = DB::connection('tenant')->table('schools')->first();
            tenancy()->end();

            if (!$row) {
                return response()->json(['error' => 'No school found in tenant database. Use Seed School to create one.'], 404);
            }

            \App\Models\School::on('mysql')->updateOrCreate(
                ['tenant_id' => $tenant->id],
                [
                    'name'    => $row->name,
                    'code'    => $row->code,
                    'address' => $row->address,
                    'phone'   => $row->phone,
                    'email'   => $row->email,
                    'website' => $row->website ?? null,
                    'status'  => 'active',
                ]
            );

            return response()->json(['message' => 'School synced to central table successfully']);

        } catch (\Throwable $e) {
            try { tenancy()->end(); } catch (\Throwable $ignored) {}
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Create a school and admin for a tenant that has no school yet.
     *
     * All fields are optional — the job auto-generates admin credentials from
     * the school email (or subdomain) when not supplied. The heavy work runs in
     * the background so this endpoint always returns quickly.
     *
     * Returns 422 immediately if the tenant already has a school (one per tenant).
     */
    public function seedSchool(Request $request, Tenant $tenant): JsonResponse
    {
        if ($tenant->status !== 'active') {
            return response()->json(['error' => 'Tenant must be active to create a school'], 422);
        }

        $validator = Validator::make($request->all(), [
            'name'           => 'nullable|string|max:255',
            'admin_email'    => 'nullable|email|max:255',
            'admin_name'     => 'nullable|string|max:255',
            'admin_password' => 'nullable|string|min:8',
            'phone'          => 'nullable|string|max:20',
            'address'        => 'nullable|string',
            'email'          => 'nullable|email|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'messages' => $validator->errors()], 422);
        }

        try {
            // Guard: one school per tenant — check before dispatching.
            tenancy()->initialize($tenant);
            $schoolExists = DB::connection('tenant')->table('schools')->exists();
            tenancy()->end();

            if ($schoolExists) {
                return response()->json([
                    'error' => 'This tenant already has a school. Use resend-welcome to re-send credentials or sync-school to repair the central mirror.',
                ], 422);
            }

            $schoolData = array_filter([
                'name'           => $request->name,
                'admin_email'    => $request->admin_email,
                'admin_name'     => $request->admin_name,
                'admin_password' => $request->admin_password,
                'phone'          => $request->phone,
                'address'        => $request->address,
                'email'          => $request->email,
            ]);

            CreateSchoolJob::dispatch($tenant->id, $schoolData)
                ->onQueue('tenant-provisioning');

            return response()->json([
                'message' => 'School creation queued. Admin credentials will be emailed once ready.',
                'status'  => 'provisioning',
            ], 202);

        } catch (\Throwable $e) {
            try { tenancy()->end(); } catch (\Throwable $ignored) {}
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Dispatch a background job to run any pending migrations on a tenant DB.
     */
    public function runMigrations(Tenant $tenant): JsonResponse
    {
        if ($tenant->status !== 'active') {
            return response()->json(['error' => 'Tenant must be active to run migrations'], 422);
        }

        MigrateTenantJob::dispatch($tenant->id)
            ->onQueue('tenant-provisioning');

        return response()->json([
            'message' => 'Migration job dispatched — check back in a few seconds',
        ]);
    }

    /**
     * List all tenants (for super admin)
     */
    public function index(Request $request): JsonResponse
    {
        $query = Tenant::query();

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        if ($request->has('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('subdomain', 'like', "%{$search}%")
                  ->orWhere('domain', 'like', "%{$search}%");
            });
        }

        // Use withCount to avoid fetching all school records — avoids unbounded payloads.
        $tenants = $query->withCount('schools')
                         ->paginate($request->get('per_page', 15));

        return response()->json([
            'tenants' => $tenants
        ]);
    }

    /**
     * Send a custom email to school admin(s) for a given tenant.
     *
     * Body fields:
     *   subject  (required)  – email subject line
     *   message  (required)  – body text (plain or HTML)
     *   is_html  (optional)  – true to treat message as raw HTML (default false)
     *   send_to  (optional)  – "admin" (default) | "all_admins" | "all_users"
     */
    public function sendMail(Request $request, Tenant $tenant): JsonResponse
    {
        if ($tenant->status !== 'active') {
            return response()->json(['error' => 'Tenant must be active to send email'], 422);
        }

        $validator = Validator::make($request->all(), [
            'subject' => 'required|string|max:255',
            'message' => 'required|string',
            'is_html' => 'sometimes|boolean',
            'send_to' => 'sometimes|in:admin,all_admins,all_users',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'messages' => $validator->errors()], 422);
        }

        try {
            // Collect recipients from the tenant DB.
            tenancy()->initialize($tenant);

            $sendTo     = $request->input('send_to', 'admin');
            $recipients = [];

            if ($sendTo === 'admin') {
                $admin = \App\Models\User::whereIn('role', ['school_admin', 'admin'])
                    ->orderBy('created_at')
                    ->first();
                if ($admin) {
                    $recipients[] = ['email' => $admin->email, 'name' => $admin->name];
                }
            } elseif ($sendTo === 'all_admins') {
                \App\Models\User::whereIn('role', ['school_admin', 'admin'])
                    ->get()
                    ->each(fn ($u) => $recipients[] = ['email' => $u->email, 'name' => $u->name]);
            } elseif ($sendTo === 'all_users') {
                \App\Models\User::where('status', 'active')
                    ->limit(200)
                    ->get()
                    ->each(fn ($u) => $recipients[] = ['email' => $u->email, 'name' => $u->name]);
            }

            tenancy()->end();

            if (empty($recipients)) {
                return response()->json(['error' => 'No recipients found in this tenant\'s database'], 404);
            }

            $subject    = $request->input('subject');
            $body       = $request->input('message');
            $isHtml     = (bool) $request->input('is_html', false);
            $appName    = config('app.name', 'Compasse');
            $senderName = $request->user()->name ?? 'Super Admin';
            $schoolName = $tenant->name;

            // Wrap plain text in a branded HTML shell.
            if (!$isHtml) {
                $escapedBody = nl2br(e($body));
                $htmlBody = <<<HTML
<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0"></head>
<body style="margin:0;padding:0;background:#f5f5f5;font-family:'Helvetica Neue',Helvetica,Arial,sans-serif;">
  <table width="100%" cellpadding="0" cellspacing="0" style="background:#f5f5f5;padding:40px 0;">
    <tr><td align="center">
      <table width="600" cellpadding="0" cellspacing="0" style="background:#ffffff;border-radius:12px;overflow:hidden;box-shadow:0 2px 12px rgba(0,0,0,0.08);">
        <tr>
          <td style="background:#1a1a2e;padding:28px 40px;text-align:center;">
            <h1 style="margin:0;color:#ffffff;font-size:24px;font-weight:700;">{$appName}</h1>
            <p style="margin:4px 0 0;color:#a0a0b8;font-size:13px;">Message for {$schoolName}</p>
          </td>
        </tr>
        <tr>
          <td style="padding:36px 40px;font-size:15px;color:#444;line-height:1.7;">
            {$escapedBody}
          </td>
        </tr>
        <tr>
          <td style="background:#f8f8f8;padding:16px 40px;border-top:1px solid #eee;text-align:center;">
            <p style="margin:0;font-size:12px;color:#aaa;">Sent by {$senderName} via {$appName}</p>
          </td>
        </tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
HTML;
                $isHtml = true;
            } else {
                $htmlBody = $body;
            }

            // One queued job per recipient so a single bad address can't block the rest.
            foreach ($recipients as $recipient) {
                SendEmailJob::dispatch(
                    $recipient['email'],
                    $subject,
                    $htmlBody,
                    [],
                    [],
                    null,
                    $isHtml,
                    'custom_admin_email',
                )->onQueue('emails');
            }

            Log::info('Super admin custom email dispatched via tenant endpoint', [
                'tenant_id'        => $tenant->id,
                'subject'          => $subject,
                'send_to'          => $sendTo,
                'recipients_count' => count($recipients),
                'sent_by'          => $request->user()->email,
            ]);

            return response()->json([
                'message'          => 'Email queued for ' . count($recipients) . ' recipient(s).',
                'recipients_count' => count($recipients),
                'recipients'       => array_column($recipients, 'email'),
            ]);

        } catch (\Throwable $e) {
            try { tenancy()->end(); } catch (\Throwable $ignored) {}
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }
}
