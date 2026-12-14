<?php

namespace App\Http\Controllers;

use App\Models\School;
use App\Support\SmsUnits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Super admin → Schools → a school → SMS units: give units, take them back, hold the school to them. */
class SmsUnitsAdminController extends Controller
{
    private function inSchool(Request $request, School $school, callable $fn): JsonResponse
    {
        if ($request->user()?->role !== 'super_admin') {
            return response()->json(['error' => 'Unauthorized'], 403);
        }
        $tenant = $school->tenant;
        if (! $tenant) {
            return response()->json(['error' => 'This school has no database yet.'], 404);
        }
        try {
            tenancy()->initialize($tenant);

            return response()->json($fn());
        } finally {
            tenancy()->end();
        }
    }

    public function show(Request $request, School $school): JsonResponse
    {
        return $this->inSchool($request, $school, fn () => SmsUnits::summary());
    }

    /** POST {units: 500, note?} gives units; a negative number takes them back. */
    public function give(Request $request, School $school): JsonResponse
    {
        $v = $request->validate(['units' => 'required|integer|not_in:0|between:-1000000,1000000', 'note' => 'nullable|string|max:200']);

        return $this->inSchool($request, $school, function () use ($v, $request) {
            SmsUnits::give((int) $v['units'], $v['note'] ?? null, $request->user()?->name);

            return SmsUnits::summary();
        });
    }

    /** PUT {limited: true} — the school can send only while it has units. */
    public function limit(Request $request, School $school): JsonResponse
    {
        $v = $request->validate(['limited' => 'required|boolean']);

        return $this->inSchool($request, $school, function () use ($v) {
            $row = DB::table('schools')->first(['id', 'settings']);
            if ($row) {
                $settings = json_decode((string) $row->settings, true) ?: [];
                $settings['sms_limited'] = (bool) $v['limited'];
                DB::table('schools')->where('id', $row->id)->update(['settings' => json_encode($settings), 'updated_at' => now()]);
            }

            return SmsUnits::summary();
        });
    }
}
