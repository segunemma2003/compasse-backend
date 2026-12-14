<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SMS units a school is given by Compasse (Super admin → Schools → SMS units). Every SMS sent uses
 * units (one per 160 characters; 153 per part when longer; 70 / 67 when it has characters outside plain
 * English). The ledger keeps what was given (+) and what was used (−); the balance is its sum.
 * A school is held to its units only when the super admin turns "Limit" on — until then it sends
 * freely and the use is still counted.
 */
class SmsUnits
{
    public static function available(): bool
    {
        try {
            // Only a school's database has the table (the central one does not).
            return Schema::hasTable('sms_units');
        } catch (\Throwable) {
            return false;
        }
    }

    public static function pages(string $message): int
    {
        $len = mb_strlen($message);
        if ($len === 0) {
            return 1;
        }
        $unicode = (bool) preg_match('/[^\x00-\x7F£€¥èéùìòÇØøÅåÄÖÑÜ§¿äöñüà]/u', $message);
        [$single, $part] = $unicode ? [70, 67] : [160, 153];

        return $len <= $single ? 1 : (int) ceil($len / $part);
    }

    public static function limited(): bool
    {
        $settings = DB::table('schools')->value('settings');
        $s = is_string($settings) ? json_decode($settings, true) : (array) $settings;

        return (bool) ($s['sms_limited'] ?? false);
    }

    public static function balance(): int
    {
        return (int) DB::table('sms_units')->sum('units');
    }

    /** Whether the school may send this many units now. */
    public static function canSend(int $units): bool
    {
        if (! self::available() || ! self::limited()) {
            return true;
        }

        return self::balance() >= $units;
    }

    public static function charge(string $message, string $to): void
    {
        if (! self::available()) {
            return;
        }
        try {
            DB::table('sms_units')->insert(['units' => -self::pages($message), 'reason' => 'SMS to ' . mb_substr($to, 0, 30), 'created_at' => now(), 'updated_at' => now()]);
        } catch (\Throwable) {
            // counting must never stop a message that has gone
        }
    }

    public static function give(int $units, ?string $note, ?string $by): void
    {
        DB::table('sms_units')->insert(['units' => $units, 'reason' => $note ?: ($units >= 0 ? 'Units given by Compasse' : 'Units taken back by Compasse'),
            'given_by' => $by, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Balance, limit and recent history, for the super admin and the school's SMS page. */
    public static function summary(): array
    {
        if (! self::available()) {
            return ['limited' => false, 'balance' => 0, 'given' => 0, 'used' => 0, 'used_30d' => 0, 'history' => []];
        }

        return [
            'limited' => self::limited(),
            'balance' => self::balance(),
            'given' => (int) DB::table('sms_units')->where('units', '>', 0)->sum('units'),
            'used' => (int) -DB::table('sms_units')->where('units', '<', 0)->sum('units'),
            'used_30d' => (int) -DB::table('sms_units')->where('units', '<', 0)->where('created_at', '>=', now()->subDays(30))->sum('units'),
            'history' => DB::table('sms_units')->where('units', '>', 0)->orWhere('reason', 'like', 'Units taken back%')
                ->orderByDesc('id')->limit(20)->get(['units', 'reason', 'given_by', 'created_at']),
        ];
    }
}
