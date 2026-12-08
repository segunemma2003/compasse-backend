<?php

namespace Tests\Feature;

use App\Http\Controllers\CbtResetController;
use App\Http\Controllers\UserController;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** The admin can reset or reopen a student's CBT, and set anyone's password. */
class CbtResetAndPasswordTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'exams' => fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->integer('duration_minutes')->nullable(), $t->timestamps(), $t->softDeletes()],
            'students' => fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('first_name'), $t->string('last_name'), $t->timestamps(), $t->softDeletes()],
            'exam_attempts' => fn ($t) => [$t->id(), $t->unsignedBigInteger('exam_id'), $t->unsignedBigInteger('student_id'), $t->dateTime('started_at')->nullable(), $t->dateTime('completed_at')->nullable(), $t->string('status')->default('in_progress'), $t->timestamp('reopened_until')->nullable(), $t->text('reset_note')->nullable(), $t->timestamps()],
            'exam_submissions' => fn ($t) => [$t->id(), $t->unsignedBigInteger('exam_id'), $t->unsignedBigInteger('student_id'), $t->timestamps()],
        ] as $n => $d) {
            Schema::dropIfExists($n);
            Schema::create($n, $d);
        }
        DB::table('exams')->insert(['id' => 1, 'name' => 'Maths', 'duration_minutes' => 60]);
        DB::table('students')->insert(['id' => 7, 'first_name' => 'Ada', 'last_name' => 'O']);
    }

    private function user(string $role): User
    {
        return User::forceCreate(['name' => $role . uniqid(), 'email' => uniqid() . '@x.io', 'password' => bcrypt('x'), 'role' => $role]);
    }

    private function req(User $u, array $data): Request
    {
        $r = Request::create('/', 'POST', $data);
        $r->setUserResolver(fn () => $u);

        return $r;
    }

    public function test_reopen_gives_extra_minutes_and_restart_starts_over(): void
    {
        $admin = $this->user('school_admin');
        $a = ExamAttempt::forceCreate(['exam_id' => 1, 'student_id' => 7, 'started_at' => now()->subHours(2), 'completed_at' => now()->subHour(), 'status' => 'completed']);
        DB::table('exam_submissions')->insert(['exam_id' => 1, 'student_id' => 7]);
        $c = app(CbtResetController::class);

        $res = $c->reset($this->req($admin, ['mode' => 'reopen', 'extra_minutes' => 15]), Exam::find(1), 7);
        $this->assertSame(200, $res->getStatusCode());
        $a->refresh();
        $this->assertSame('in_progress', $a->status);
        $this->assertEqualsWithDelta(45, $a->started_at->diffInMinutes(now()), 1, '15 of 60 minutes left');
        $this->assertNotNull(CbtResetController::reopened(1, 7));

        $res = $c->reset($this->req($admin, ['mode' => 'restart']), Exam::find(1), 7);
        $this->assertSame(200, $res->getStatusCode());
        $this->assertSame('abandoned', $a->fresh()->status);
        $fresh = ExamAttempt::where('exam_id', 1)->where('student_id', 7)->latest('id')->first();
        $this->assertNotSame($a->id, $fresh->id);
        $this->assertNull($fresh->started_at);
        $this->assertSame(0, DB::table('exam_submissions')->count(), 'the old score is gone');
    }

    public function test_time_spent_is_start_to_finish_and_never_more_than_the_exam(): void
    {
        $done = (object) ['started_at' => now()->subMinutes(50), 'completed_at' => now()->subMinutes(8), 'status' => 'completed', 'updated_at' => now()];
        $this->assertSame(42 * 60, \App\Http\Controllers\CbtReportController::secondsSpent($done, 60));
        $writing = (object) ['started_at' => now()->subMinutes(90), 'completed_at' => null, 'status' => 'in_progress', 'updated_at' => now()];
        $this->assertSame(60 * 60, \App\Http\Controllers\CbtReportController::secondsSpent($writing, 60), 'capped at the duration');
        $this->assertNull(\App\Http\Controllers\CbtReportController::secondsSpent((object) ['started_at' => null], 60));
    }

    public function test_reopen_never_gives_more_than_the_whole_exam(): void
    {
        $a = ExamAttempt::forceCreate(['exam_id' => 1, 'student_id' => 7, 'started_at' => now()->subHours(2), 'completed_at' => now()->subHour(), 'status' => 'completed']);
        app(CbtResetController::class)->reset($this->req($this->user('school_admin'), ['mode' => 'reopen', 'extra_minutes' => 300]), Exam::find(1), 7);
        $this->assertLessThanOrEqual(1, $a->fresh()->started_at->diffInMinutes(now()), 'the full 60 minutes, not 300');
    }

    public function test_a_teacher_cannot_reset_an_exam(): void
    {
        $res = app(CbtResetController::class)->reset($this->req($this->user('teacher'), ['mode' => 'restart']), Exam::find(1), 7);
        $this->assertSame(403, $res->getStatusCode());
    }

    public function test_admin_sets_anyones_password(): void
    {
        $admin = $this->user('school_admin');
        $parent = $this->user('parent');
        $res = app(UserController::class)->setPassword($this->req($admin, ['password' => 'newpass99']), $parent->id);
        $this->assertSame(200, $res->getStatusCode());
        $this->assertTrue(Hash::check('newpass99', $parent->fresh()->password));

        $res = app(UserController::class)->setPassword($this->req($admin, []), $parent->id);
        $pass = $res->getData(true)['password'];
        $this->assertTrue(Hash::check($pass, $parent->fresh()->password), 'reset to a generated one');

        $boss = $this->user('super_admin');
        $this->assertSame(403, app(UserController::class)->setPassword($this->req($admin, ['password' => 'xxxxxx1']), $boss->id)->getStatusCode());
    }
}
