<?php

namespace Tests\Feature;

use App\Http\Controllers\CheckpointReportController;
use App\Http\Controllers\MyProfileController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The progress report is published per class and term; parents can change their own names. */
class ProgressReportPublishTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'classes' => fn ($t) => [$t->id(), $t->string('name'), $t->timestamps()],
            'academic_years' => fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->timestamps()],
            'progress_report_publications' => fn ($t) => [$t->id(), $t->unsignedBigInteger('class_id'), $t->unsignedBigInteger('academic_year_id'), $t->unsignedBigInteger('term_id')->default(0), $t->unsignedBigInteger('published_by')->nullable(), $t->timestamp('published_at')->nullable(), $t->timestamps()],
            'guardians' => fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('first_name')->nullable(), $t->string('middle_name')->nullable(), $t->string('last_name')->nullable(), $t->string('phone')->nullable(), $t->string('address')->nullable(), $t->timestamps(), $t->softDeletes()],
            'teachers' => fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->timestamps(), $t->softDeletes()],
            'audit_logs' => fn ($t) => [$t->id(), $t->string('subject_type')->nullable(), $t->unsignedBigInteger('subject_id')->nullable(), $t->string('action')->nullable(), $t->text('summary')->nullable(), $t->json('changes')->nullable(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('user_name')->nullable(), $t->timestamps()],
        ] as $n => $d) {
            Schema::dropIfExists($n);
            Schema::create($n, $d);
        }
        DB::table('classes')->insert(['id' => 4, 'name' => 'NURSERY']);
        DB::table('academic_years')->insert(['id' => 1, 'name' => '2026/2027']);
    }

    private function user(string $role, string $name = 'X'): User
    {
        return User::forceCreate(['name' => $name, 'email' => uniqid() . '@x.io', 'password' => bcrypt('x'), 'role' => $role]);
    }

    private function req(User $u, array $data, string $method = 'POST'): Request
    {
        $r = Request::create('/', $method, $data);
        $r->setUserResolver(fn () => $u);

        return $r;
    }

    public function test_admin_publishes_and_recalls_a_class_progress_report(): void
    {
        $c = app(CheckpointReportController::class);
        $this->assertFalse(CheckpointReportController::isPublished(4, 1, 2));
        $this->assertSame(403, $c->publish($this->req($this->user('teacher'), ['class_id' => 4, 'academic_year_id' => 1, 'term_id' => 2, 'publish' => true]))->getStatusCode());

        $admin = $this->user('school_admin');
        $this->assertSame(200, $c->publish($this->req($admin, ['class_id' => 4, 'academic_year_id' => 1, 'term_id' => 2, 'publish' => true]))->getStatusCode());
        $this->assertTrue(CheckpointReportController::isPublished(4, 1, 2));
        $this->assertFalse(CheckpointReportController::isPublished(4, 1, 3), 'another term is not');

        $c->publish($this->req($admin, ['class_id' => 4, 'academic_year_id' => 1, 'term_id' => 2, 'publish' => false]));
        $this->assertFalse(CheckpointReportController::isPublished(4, 1, 2));
    }

    public function test_a_parent_changes_the_name_on_their_login_and_their_own_names(): void
    {
        $u = $this->user('parent', 'MR. & MRS. BANKOLE OWOEYE');
        DB::table('guardians')->insert(['user_id' => $u->id, 'first_name' => 'AYOTUNDE', 'last_name' => 'OWOEYE']);
        $p = app(MyProfileController::class);
        $this->assertContains('display_name', $p->show($this->req($u, [], 'GET'))->getData(true)['editable']);

        $res = $p->update($this->req($u, ['display_name' => 'Ayotunde Owoeye', 'first_name' => 'Ayotunde', 'last_name' => 'Owoeye', 'address' => '5 Ade St'], 'PUT'));
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('Ayotunde Owoeye', $u->fresh()->name);
        $this->assertSame('Ayotunde', DB::table('guardians')->value('first_name'));
        $this->assertSame('5 Ade St', DB::table('guardians')->value('address'));
    }
}
