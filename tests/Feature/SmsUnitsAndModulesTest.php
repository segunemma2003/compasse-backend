<?php

namespace Tests\Feature;

use App\Jobs\SendSMSJob;
use App\Models\School;
use App\Services\SubscriptionService;
use App\Support\SmsUnits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** SMS units Compasse gives a school, and the super admin's module choice being what the school gets. */
class SmsUnitsAndModulesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        \App\Support\PlatformSettings::flush();
        Schema::dropIfExists('schools');
        Schema::create('schools', fn ($t) => [$t->id(), $t->string('name'), $t->json('settings')->nullable(), $t->timestamps()]);
        (require database_path('migrations/tenant/2026_11_21_100000_create_sms_logs_table.php'))->up();
        (require database_path('migrations/tenant/2026_12_14_100004_create_sms_units_table.php'))->up();
    }

    private function school(array $settings): School
    {
        $id = DB::table('schools')->insertGetId(['name' => 'Quiver', 'settings' => json_encode($settings), 'created_at' => now(), 'updated_at' => now()]);

        return School::find($id);
    }

    public function test_units_per_message(): void
    {
        $this->assertSame(1, SmsUnits::pages('Hello'));
        $this->assertSame(1, SmsUnits::pages(str_repeat('a', 160)));
        $this->assertSame(2, SmsUnits::pages(str_repeat('a', 161)));
        $this->assertSame(3, SmsUnits::pages(str_repeat('a', 307)));
        $this->assertSame(2, SmsUnits::pages(str_repeat('a', 69) . '✓ done'));   // not plain English: 70 a part
    }

    public function test_a_limited_school_sends_only_while_it_has_units_and_each_sms_uses_them(): void
    {
        $this->school(['sms_limited' => true]);
        \App\Support\PlatformSettings::set('sms_provider', 'smslive247');
        \App\Support\PlatformSettings::set('sms_api_key', 'key');
        Http::fake(['api.smslive247.com/*' => Http::response(['status' => 'ok'], 200)]);

        try {
            (new SendSMSJob('08030000001', 'Hi', 'QUIVER'))->handle();
            $this->fail('a school with no units should not send');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('No SMS units left', $e->getMessage());
            $this->assertTrue(SendSMSJob::isPermanent($e->getMessage()));
        }
        Http::assertNothingSent();

        SmsUnits::give(3, null, 'Super Admin');
        (new SendSMSJob('08030000001', str_repeat('a', 200), 'QUIVER'))->handle();   // 2 units
        $this->assertSame(1, SmsUnits::balance());
        $this->assertTrue(SmsUnits::canSend(1));
        $this->assertFalse(SmsUnits::canSend(2));

        $s = SmsUnits::summary();
        $this->assertSame([true, 1, 3, 2], [$s['limited'], $s['balance'], $s['given'], $s['used']]);
    }

    public function test_an_unlimited_school_sends_freely_and_its_use_is_counted(): void
    {
        $this->school([]);
        \App\Support\PlatformSettings::set('sms_provider', 'smslive247');
        \App\Support\PlatformSettings::set('sms_api_key', 'key');
        Http::fake(['api.smslive247.com/*' => Http::response(['status' => 'ok'], 200)]);

        (new SendSMSJob('08030000001', 'Hi', 'QUIVER'))->handle();
        $this->assertSame(-1, SmsUnits::balance());
        $this->assertTrue(SmsUnits::canSend(100));
    }

    public function test_the_super_admins_module_list_is_what_the_school_gets(): void
    {
        $school = $this->school(['modules' => ['student_management', 'cbt'], 'features' => ['parent_portal']]);
        $modules = app(SubscriptionService::class)->getSchoolModules($school);
        sort($modules);
        $this->assertSame(['cbt', 'parent_portal', 'student_management'], $modules);
        $this->assertFalse(app(SubscriptionService::class)->hasModuleAccess($school, 'hostel_management'));
    }

    public function test_old_module_names_are_tidied_and_results_and_payroll_kept(): void
    {
        $this->school(['modules' => ['cbt', 'library', 'finance', 'communication', 'exam_management', 'staff_management']]);
        (require database_path('migrations/tenant/2026_12_14_100003_tidy_school_modules.php'))->up();
        $modules = json_decode(DB::table('schools')->value('settings'), true)['modules'];
        sort($modules);
        $this->assertSame(['cbt', 'payroll_management', 'result_management', 'staff_management'], $modules);
    }
}
