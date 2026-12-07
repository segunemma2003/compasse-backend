<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Duty roster. Leadership puts teachers on duty for a week, or on a day of the week for the whole
 * term (e.g. every Monday); only the teacher(s) on duty that day (and leadership) can clock other
 * staff in and out. Everyone can still clock themselves.
 */
class StaffDutyController extends Controller
{
    public const LEADERSHIP = ['super_admin', 'school_admin', 'principal', 'vice_principal', 'admin'];

    public static function weekStart($date = null): string
    {
        return Carbon::parse($date ?? now())->startOfWeek(Carbon::MONDAY)->toDateString();
    }

    /** Can this user record attendance for other staff on this date? */
    public static function canMarkStaff($user, $date = null): bool
    {
        if (! $user) {
            return false;
        }
        if (in_array($user->role, self::LEADERSHIP, true) || \App\Support\RoleCapabilityService::userCan($user, 'staff_attendance.manage', \App\Models\School::first()?->id)) {
            return true;
        }

        return Schema::hasTable('staff_duties') && self::onDutyQuery($date)->where('staff_duties.user_id', $user->id)->exists();
    }

    private static function hasWeekdays(): bool
    {
        return Schema::hasColumn('staff_duties', 'weekday');
    }

    /** Terms whose dates include $date (and the current term when it has no dates). */
    private static function termIdsOn(string $date): array
    {
        if (! Schema::hasTable('terms')) {
            return [];
        }

        return DB::table('terms')->where(fn ($q) => $q->where(fn ($w) => $w->whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date))
            ->orWhere(fn ($w) => $w->where('is_current', true)->where(fn ($x) => $x->whereNull('start_date')->orWhereNull('end_date'))))
            ->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    /** Duty rows covering $date: that week's roster, or that weekday for the term. */
    public static function onDutyQuery($date = null)
    {
        $day = Carbon::parse($date ?? now());
        $q = DB::table('staff_duties');
        if (! self::hasWeekdays()) {
            return $q->where('week_start', self::weekStart($day));
        }
        $terms = self::termIdsOn($day->toDateString());

        return $q->where(fn ($w) => $w->where('staff_duties.week_start', self::weekStart($day))
            ->orWhere(fn ($x) => $x->whereNull('staff_duties.week_start')->where('staff_duties.weekday', $day->dayOfWeekIso)
                ->where(fn ($t) => $t->whereNull('staff_duties.term_id')->orWhereIn('staff_duties.term_id', $terms ?: [0]))));
    }

    /** GET /staff-duties?week=YYYY-MM-DD — who is on duty that week (and the next few). */
    public function index(Request $request): JsonResponse
    {
        $u = $request->user() ?: auth()->user();
        // Staff information: not for parents or students.
        if (in_array($u?->role, ['parent', 'guardian', 'student'], true)) {
            return $this->forbiddenResponse('The duty roster is for staff.');
        }
        $start = self::weekStart($request->input('week'));
        $day = $request->input('week') ?: now()->toDateString();
        $cols = ['staff_duties.id', 'staff_duties.user_id', 'staff_duties.week_start', 'staff_duties.duty', 'staff_duties.notes', 'users.name'];
        $rows = DB::table('staff_duties')->leftJoin('users', 'users.id', '=', 'staff_duties.user_id')
            ->where('week_start', '>=', $start)->where('week_start', '<=', Carbon::parse($start)->addWeeks(7)->toDateString())
            ->orderBy('week_start')->orderBy('users.name')
            ->get($cols);
        $weekdays = collect();
        if (self::hasWeekdays()) {
            $weekdays = DB::table('staff_duties')->leftJoin('users', 'users.id', '=', 'staff_duties.user_id')
                ->leftJoin('terms', 'terms.id', '=', 'staff_duties.term_id')
                ->whereNull('staff_duties.week_start')->whereNotNull('staff_duties.weekday')
                ->where(fn ($q) => $q->whereNull('staff_duties.term_id')->orWhereNull('terms.end_date')->orWhereDate('terms.end_date', '>=', now()->subDays(1)->toDateString()))
                ->orderBy('staff_duties.weekday')->orderBy('users.name')
                ->get(array_merge($cols, ['staff_duties.weekday', 'staff_duties.term_id', 'terms.name as term_name']));
        }
        $onDuty = self::onDutyQuery($day)->leftJoin('users', 'users.id', '=', 'staff_duties.user_id')->orderBy('users.name')->get($cols)->unique('user_id')->values();

        return response()->json([
            'week_start' => $start,
            'duties' => $rows,
            'weekday_duties' => $weekdays,
            'current_term_id' => Schema::hasTable('terms') ? DB::table('terms')->where('is_current', true)->value('id') : null,
            'can_manage' => in_array($u?->role, self::LEADERSHIP, true) || $this->roleCan($request, 'duty_roster.manage'),
            'can_mark_staff' => self::canMarkStaff($u, $day),
            'on_duty' => $onDuty,
        ]);
    }

    /** POST /staff-duties {user_ids[], week_start, duty?, notes?} */
    public function store(Request $request): JsonResponse
    {
        $u = $request->user() ?: auth()->user();
        if (! in_array($u?->role, self::LEADERSHIP, true) && ! $this->roleCan($request, 'duty_roster.manage')) {
            return $this->forbiddenResponse('Only the school leadership sets the duty roster.');
        }
        $v = $request->validate([
            'user_ids' => 'required|array|min:1', 'user_ids.*' => 'integer|exists:users,id',
            'week_start' => 'required_without:weekdays|nullable|date', 'duty' => 'nullable|string|max:100', 'notes' => 'nullable|string|max:255',
            // Every Monday / Tuesday … of a term (term_id null or "all" = every term).
            'weekdays' => 'nullable|array', 'weekdays.*' => 'integer|between:1,7', 'term_id' => 'nullable',
        ]);
        if (! empty($v['weekdays'])) {
            if (! self::hasWeekdays()) {
                return response()->json(['error' => 'Duty by day of the week is not set up for this school yet.'], 422);
            }
            $termId = ($v['term_id'] ?? null) === 'all' ? null : (($v['term_id'] ?? null) ?: DB::table('terms')->where('is_current', true)->value('id'));
            $termName = $termId ? DB::table('terms')->where('id', $termId)->value('name') : null;
            $names = [];
            foreach (array_unique($v['weekdays']) as $wd) {
                $names[] = Carbon::create(2024, 1, 1)->addDays($wd - 1)->format('l');   // 1 Jan 2024 was a Monday
                foreach ($v['user_ids'] as $id) {
                    DB::table('staff_duties')->updateOrInsert(['user_id' => $id, 'week_start' => null, 'weekday' => $wd, 'term_id' => $termId], [
                        'duty' => ($v['duty'] ?? null) ?: 'Teacher on duty', 'notes' => $v['notes'] ?? null, 'assigned_by' => $u->id,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
            foreach ($v['user_ids'] as $id) {
                \App\Models\Notification::create(['user_id' => $id, 'type' => 'info', 'title' => 'You are on duty',
                    'message' => (($v['duty'] ?? null) ?: 'Teacher on duty') . ' every ' . implode(' and ', $names) . ($termName ? " this term ({$termName})" : '') . '. You can clock staff in and out on those days.']);
            }

            return response()->json(['message' => 'Duty roster updated'], 201);
        }
        $week = self::weekStart($v['week_start']);
        foreach ($v['user_ids'] as $id) {
            DB::table('staff_duties')->updateOrInsert(['user_id' => $id, 'week_start' => $week], [
                'duty' => ($v['duty'] ?? null) ?: 'Teacher on duty', 'notes' => $v['notes'] ?? null, 'assigned_by' => $u->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            \App\Models\Notification::create(['user_id' => $id, 'type' => 'info', 'title' => 'You are on duty',
                'message' => (($v['duty'] ?? null) ?: 'Teacher on duty') . ' for the week of ' . Carbon::parse($week)->format('j M Y') . '. You can clock staff in and out that week.']);
        }

        return response()->json(['message' => 'Duty roster updated'], 201);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $u = $request->user() ?: auth()->user();
        if (! in_array($u?->role, self::LEADERSHIP, true) && ! $this->roleCan($request, 'duty_roster.manage')) {
            return $this->forbiddenResponse();
        }
        DB::table('staff_duties')->where('id', $id)->delete();

        return response()->json(['message' => 'Removed']);
    }
}
