<?php

use App\Services\SubscriptionService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The super admin's module list for a school is now what the school gets. Results and Payroll were
 * not checked before, so every school had them: they are added where missing so nobody loses them.
 * Old names nothing uses (exam_management, library, finance, communication) are removed, so the
 * super admin's count reads e.g. 16/17 and not 19/16.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('schools')) {
            return;
        }
        foreach (DB::table('schools')->get(['id', 'settings']) as $row) {
            $settings = json_decode((string) $row->settings, true);
            if (! is_array($settings) || empty($settings['modules']) || ! is_array($settings['modules'])) {
                continue;
            }
            $modules = array_values(array_diff($settings['modules'], ['exam_management', 'library', 'finance', 'communication']));
            foreach (['result_management', 'payroll_management'] as $m) {
                if (! in_array($m, $modules, true)) {
                    $modules[] = $m;
                }
            }
            $settings['modules'] = array_values(array_unique($modules));
            DB::table('schools')->where('id', $row->id)->update(['settings' => json_encode($settings)]);
            try {
                if ($school = \App\Models\School::find($row->id)) {
                    app(SubscriptionService::class)->invalidateCache($school);
                }
            } catch (\Throwable) {
                // The cache lasts five minutes at most.
            }
        }
    }

    public function down(): void
    {
    }
};
