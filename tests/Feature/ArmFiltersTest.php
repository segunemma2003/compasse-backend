<?php

namespace Tests\Feature;

use App\Http\Controllers\StoryFeedController;
use App\Models\Story;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** A class story sent to some arms only reaches those arms' students and parents. */
class ArmFiltersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'stories' => fn ($t) => [$t->id(), $t->unsignedBigInteger('school_id')->nullable(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('title')->nullable(), $t->text('content')->nullable(), $t->string('type')->nullable(), $t->json('media')->nullable(), $t->string('visibility'), $t->json('visible_to_classes')->nullable(), $t->json('visible_to_sections')->nullable(), $t->json('tags')->nullable(), $t->boolean('is_pinned')->default(false), $t->boolean('is_active')->default(true), $t->boolean('allow_comments')->default(true), $t->boolean('allow_reactions')->default(true), $t->integer('reactions_count')->default(0), $t->timestamp('expires_at')->nullable(), $t->timestamps(), $t->softDeletes()],
            'students' => fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->unsignedBigInteger('class_id')->nullable(), $t->unsignedBigInteger('arm_id')->nullable(), $t->string('first_name'), $t->string('last_name'), $t->string('status')->nullable(), $t->timestamps(), $t->softDeletes()],
            'guardians' => fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('first_name')->nullable(), $t->string('last_name')->nullable(), $t->timestamps(), $t->softDeletes()],
            'guardian_students' => fn ($t) => [$t->id(), $t->unsignedBigInteger('guardian_id'), $t->unsignedBigInteger('student_id'), $t->timestamps()],
        ] as $n => $d) {
            Schema::dropIfExists($n);
            Schema::create($n, $d);
        }
    }

    private function user(string $role): User
    {
        return User::forceCreate(['name' => $role . uniqid(), 'email' => uniqid() . '@x.io', 'password' => bcrypt('x'), 'role' => $role]);
    }

    public function test_a_story_for_one_arm_is_seen_only_by_that_arms_families(): void
    {
        $gold = $this->user('student');
        $diamond = $this->user('student');
        $goldParent = $this->user('parent');
        DB::table('students')->insert([
            ['id' => 1, 'user_id' => $gold->id, 'class_id' => 5, 'arm_id' => 1, 'first_name' => 'A', 'last_name' => 'G'],
            ['id' => 2, 'user_id' => $diamond->id, 'class_id' => 5, 'arm_id' => 2, 'first_name' => 'B', 'last_name' => 'D'],
        ]);
        DB::table('guardians')->insert(['id' => 1, 'user_id' => $goldParent->id]);
        DB::table('guardian_students')->insert(['guardian_id' => 1, 'student_id' => 1]);

        $goldOnly = Story::create(['user_id' => 1, 'content' => 'Gold trip', 'type' => 'text', 'visibility' => 'class_specific', 'visible_to_classes' => [5], 'visible_to_sections' => ['5:1']]);
        $whole = Story::create(['user_id' => 1, 'content' => 'Class news', 'type' => 'text', 'visibility' => 'class_specific', 'visible_to_classes' => [5], 'visible_to_sections' => null]);
        $wholeStar = Story::create(['user_id' => 1, 'content' => 'Both', 'type' => 'text', 'visibility' => 'class_specific', 'visible_to_classes' => [5], 'visible_to_sections' => ['5:*']]);

        $c = app(StoryFeedController::class);
        $this->assertTrue($c->canView($goldOnly, $gold));
        $this->assertTrue($c->canView($goldOnly, $goldParent));
        $this->assertFalse($c->canView($goldOnly, $diamond), 'another arm does not see it');
        $this->assertTrue($c->canView($whole, $diamond));
        $this->assertTrue($c->canView($wholeStar, $diamond));
    }
}
