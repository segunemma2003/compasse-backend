<?php

namespace Tests\Feature;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** A subject teacher for one arm sees and scores only that arm; without an arm, the whole class. */
class SubjectTeacherArmTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'teachers' => fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('first_name')->nullable(), $t->string('last_name')->nullable(), $t->timestamps(), $t->softDeletes()],
            'classes' => fn ($t) => [$t->id(), $t->string('name'), $t->unsignedBigInteger('class_teacher_id')->nullable(), $t->timestamps()],
            'class_arm' => fn ($t) => [$t->id(), $t->unsignedBigInteger('class_id'), $t->unsignedBigInteger('arm_id'), $t->unsignedBigInteger('class_teacher_id')->nullable()],
            'subjects' => fn ($t) => [$t->id(), $t->string('name'), $t->unsignedBigInteger('class_id')->nullable(), $t->boolean('is_optional')->nullable(), $t->timestamps()],
            'teacher_subjects' => fn ($t) => [$t->id(), $t->unsignedBigInteger('teacher_id'), $t->unsignedBigInteger('subject_id'), $t->unsignedBigInteger('class_id')->nullable(), $t->unsignedBigInteger('arm_id')->nullable(), $t->string('status')->default('active'), $t->timestamps()],
            'students' => fn ($t) => [$t->id(), $t->unsignedBigInteger('class_id')->nullable(), $t->unsignedBigInteger('arm_id')->nullable(), $t->string('first_name')->nullable(), $t->string('last_name')->nullable(), $t->string('status')->nullable(), $t->timestamps(), $t->softDeletes()],
            'student_subjects' => fn ($t) => [$t->id(), $t->unsignedBigInteger('student_id'), $t->unsignedBigInteger('subject_id'), $t->string('status')->default('active'), $t->timestamps()],
        ] as $n => $d) {
            Schema::dropIfExists($n);
            Schema::create($n, $d);
        }
        DB::table('classes')->insert(['id' => 5, 'name' => 'JSS ONE']);
        DB::table('subjects')->insert(['id' => 9, 'name' => 'Maths', 'class_id' => 5, 'is_optional' => false]);
        DB::table('students')->insert([
            ['id' => 1, 'class_id' => 5, 'arm_id' => 1, 'first_name' => 'Gold'],
            ['id' => 2, 'class_id' => 5, 'arm_id' => 2, 'first_name' => 'Diamond'],
        ]);
    }

    private function teacher(?int $armId): User
    {
        $u = User::forceCreate(['name' => 'T' . uniqid(), 'email' => uniqid() . '@x.io', 'password' => bcrypt('x'), 'role' => 'teacher']);
        $tid = DB::table('teachers')->insertGetId(['user_id' => $u->id, 'first_name' => 'T']);
        DB::table('teacher_subjects')->insert(['teacher_id' => $tid, 'subject_id' => 9, 'class_id' => 5, 'arm_id' => $armId]);

        return $u;
    }

    private function probe(): object
    {
        return new class extends Controller {
            public function limit(User $u): ?array { return $this->subjectArmLimit($u, 9, 5); }
            public function roster(User $u): ?array { return $this->accessibleStudentIds($u); }
        };
    }

    public function test_an_arm_teacher_gets_only_that_arm(): void
    {
        $gold = $this->teacher(1);
        $this->assertSame([1], $this->probe()->limit($gold));
        $this->assertSame([1], $this->probe()->roster($gold), 'Diamond pupils are not on their roster');
    }

    public function test_a_teacher_with_no_arm_keeps_the_whole_class(): void
    {
        $all = $this->teacher(null);
        $this->assertNull($this->probe()->limit($all));
        $roster = $this->probe()->roster($all);
        sort($roster);
        $this->assertSame([1, 2], $roster);
    }
}
