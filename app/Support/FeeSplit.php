<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What the school does with fee money, without showing it on the invoice: a fee line such as
 * "School Fees" is split into its parts (e.g. Lesson fees 50,000 + PTA 10,000, the rest Tuition).
 * Parents see and pay one "School Fees" line; the school's report shows every part billed, paid
 * and owing, and downloads as a spreadsheet.
 *
 * Settings key fee_splits = [{"item": "School Fees", "rest": "Tuition", "class_ids": [3, 4], "parts": [{"name": "PTA", "amount": 10000} | {"name": "…", "percent": 5}]}]
 * class_ids empty = every class; a rule for the pupil's class wins over one for every class.
 * A payment is shared across a fee's lines, and a line's share across its parts, in proportion to their amounts.
 */
class FeeSplit
{
    /** @return array<int, array{item: string, rest: string, class_ids: int[], parts: array<int, array{name: string, amount: ?float, percent: ?float}>}> */
    public static function rules(): array
    {
        $raw = json_decode((string) (DB::table('settings')->where('key', 'fee_splits')->value('value') ?? ''), true);

        return self::clean(is_array($raw) ? $raw : []);
    }

    public static function clean(array $rules): array
    {
        return collect($rules)->map(fn ($r) => [
            'item' => trim((string) ($r['item'] ?? '')),
            'rest' => trim((string) ($r['rest'] ?? '')) ?: 'Tuition',
            'class_ids' => collect((array) ($r['class_ids'] ?? []))->map(fn ($id) => (int) $id)->filter()->unique()->values()->all(),
            'parts' => collect((array) ($r['parts'] ?? []))->map(fn ($p) => [
                'name' => trim((string) ($p['name'] ?? '')),
                'amount' => isset($p['amount']) && $p['amount'] !== '' && $p['amount'] !== null ? max(0, (float) $p['amount']) : null,
                'percent' => isset($p['percent']) && $p['percent'] !== '' && $p['percent'] !== null ? min(100, max(0, (float) $p['percent'])) : null,
            ])->filter(fn ($p) => $p['name'] !== '' && ($p['amount'] !== null || $p['percent'] !== null))->values()->all(),
        ])->filter(fn ($r) => $r['item'] !== '' && $r['parts'])->values()->all();
    }

    public static function save(array $rules): array
    {
        $clean = self::clean($rules);
        DB::table('settings')->updateOrInsert(['key' => 'fee_splits'], ['value' => json_encode($clean), 'updated_at' => now(), 'created_at' => now()]);

        return $clean;
    }

    /**
     * The rule for a fee line ("School Fees Amt" matches "School Fees"), if any: one set for the
     * pupil's class first, then one for every class.
     */
    private static function ruleFor(string $itemName, array $rules, ?int $classId = null): ?array
    {
        $n = mb_strtolower(trim($itemName));
        $general = null;
        foreach ($rules as $r) {
            $k = mb_strtolower($r['item']);
            if ($n !== $k && ! str_starts_with($n, $k)) {
                continue;
            }
            $classes = $r['class_ids'] ?? [];
            if (! $classes) {
                $general ??= $r;
            } elseif ($classId && in_array($classId, $classes, true)) {
                return $r;
            }
        }

        return $general;
    }

    /** A line's amount in parts: [part name => amount]. */
    public static function splitLine(string $itemName, float $amount, array $rules, ?int $classId = null): array
    {
        $rule = self::ruleFor($itemName, $rules, $classId);
        if (! $rule || $amount <= 0) {
            return [$itemName => $amount];
        }
        $out = [];
        $left = $amount;
        foreach ($rule['parts'] as $p) {
            $v = $p['amount'] !== null ? (float) $p['amount'] : round($amount * (float) $p['percent'] / 100, 2);
            $v = min($v, $left);
            if ($v > 0) {
                $out[$p['name']] = ($out[$p['name']] ?? 0) + $v;
                $left -= $v;
            }
        }
        if ($left > 0.004) {
            $out[$rule['rest']] = ($out[$rule['rest']] ?? 0) + round($left, 2);
        }

        return $out;
    }

    /**
     * Billed / paid / owing per part, for every fee in the filter, by student.
     *
     * @return array{parts: string[], rows: array, totals: array}
     */
    public static function report(?int $termId = null, ?int $yearId = null, ?int $classId = null): array
    {
        $rules = self::rules();
        $fees = DB::table('fees')
            ->join('students', 'students.id', '=', 'fees.student_id')
            ->leftJoin('classes', 'classes.id', '=', 'students.class_id')
            ->whereNull('students.deleted_at')
            ->where('fees.status', '!=', 'cancelled')
            ->when($termId, fn ($q) => $q->where('fees.term_id', $termId))
            ->when($yearId, fn ($q) => $q->where('fees.academic_year_id', $yearId))
            ->when($classId, fn ($q) => $q->where('students.class_id', $classId))
            ->orderBy('classes.name')->orderBy('students.last_name')->orderBy('students.first_name')
            ->get(['fees.id', 'fees.amount', 'fees.amount_paid', 'fees.fee_type', 'fees.description', 'fees.student_id', 'students.class_id',
                'students.first_name', 'students.last_name', 'students.admission_number', 'classes.name as class_name']);

        $items = Schema::hasTable('fee_items') && $fees->isNotEmpty()
            ? DB::table('fee_items')->whereIn('fee_id', $fees->pluck('id'))->get(['fee_id', 'name', 'amount'])->groupBy('fee_id')
            : collect();

        $parts = [];
        $rows = [];
        foreach ($fees as $f) {
            $amount = (float) $f->amount;
            $paid = min((float) $f->amount_paid, $amount > 0 ? $amount : (float) $f->amount_paid);
            $lines = ($items[$f->id] ?? collect())->filter(fn ($i) => (float) $i->amount > 0);
            $lineSum = (float) $lines->sum('amount');
            // No lines (or lines that do not add up to the fee): the fee is one line.
            if ($lines->isEmpty() || abs($lineSum - $amount) > 0.01) {
                $lines = collect([(object) ['name' => trim((string) ($f->description ?: $f->fee_type ?: 'Fees')), 'amount' => $amount]]);
                $lineSum = $amount;
            }
            $key = $f->student_id;
            $rows[$key] ??= ['student' => trim("{$f->first_name} {$f->last_name}"), 'admission_number' => $f->admission_number, 'class' => $f->class_name, 'billed' => [], 'paid' => []];
            foreach ($lines as $line) {
                foreach (self::splitLine((string) $line->name, (float) $line->amount, $rules, (int) $f->class_id ?: null) as $part => $billed) {
                    $parts[$part] = true;
                    $share = $lineSum > 0 ? $billed / $lineSum : 0;
                    $rows[$key]['billed'][$part] = round(($rows[$key]['billed'][$part] ?? 0) + $billed, 2);
                    $rows[$key]['paid'][$part] = round(($rows[$key]['paid'][$part] ?? 0) + $paid * $share, 2);
                }
            }
        }

        $parts = array_keys($parts);
        $totals = ['billed' => [], 'paid' => [], 'owing' => []];
        foreach ($rows as &$r) {
            $r['owing'] = [];
            foreach ($parts as $p) {
                $b = $r['billed'][$p] ?? 0;
                $pd = $r['paid'][$p] ?? 0;
                $r['owing'][$p] = round(max(0, $b - $pd), 2);
                $totals['billed'][$p] = round(($totals['billed'][$p] ?? 0) + $b, 2);
                $totals['paid'][$p] = round(($totals['paid'][$p] ?? 0) + $pd, 2);
                $totals['owing'][$p] = round(($totals['owing'][$p] ?? 0) + $r['owing'][$p], 2);
            }
        }
        unset($r);

        // Each item (Tuition, After-school, Uniform …): how many students were billed for it and
        // how many have paid it in full, in part or not at all.
        $items = [];
        foreach ($parts as $p) {
            $billedRows = array_filter($rows, fn ($r) => ($r['billed'][$p] ?? 0) > 0);
            $full = count(array_filter($billedRows, fn ($r) => ($r['owing'][$p] ?? 0) <= 0.5));
            $none = count(array_filter($billedRows, fn ($r) => ($r['paid'][$p] ?? 0) <= 0.5));
            $items[] = ['item' => $p, 'billed' => $totals['billed'][$p] ?? 0, 'paid' => $totals['paid'][$p] ?? 0, 'owing' => $totals['owing'][$p] ?? 0,
                'students' => count($billedRows), 'paid_in_full' => $full, 'part_paid' => count($billedRows) - $full - $none, 'not_paid' => $none];
        }

        return ['parts' => $parts, 'rows' => array_values($rows), 'totals' => $totals, 'items' => $items];
    }

    /** The set-up in words, for the top of the download: "School Fees (YEAR 7, YEAR 8): PTA ₦10,000; Lesson fees 5%; the rest Tuition". */
    public static function describeRules(?array $rules = null): array
    {
        $rules ??= self::rules();
        $classNames = DB::table('classes')->pluck('name', 'id');

        return array_map(function ($r) use ($classNames) {
            $who = $r['class_ids'] ? implode(', ', array_map(fn ($id) => (string) ($classNames[$id] ?? "class {$id}"), $r['class_ids'])) : 'All classes';
            $parts = array_map(fn ($p) => $p['amount'] !== null ? "{$p['name']} " . number_format((float) $p['amount'], 2) : "{$p['name']} {$p['percent']}%", $r['parts']);

            return [$r['item'], $who, implode('; ', $parts) . "; the rest {$r['rest']}"];
        }, $rules);
    }

    /** The report as a spreadsheet (CSV, opens in Excel): Billed, Paid and Owing columns for each part. */
    public static function csv(array $report): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF"); // so Excel reads ₦ and accents correctly
        // How the split is set, first — so whoever opens the file can see where each figure comes from.
        fputcsv($out, ['HOW THE FEE SPLIT IS SET']);
        fputcsv($out, ['Fee line', 'Classes', 'Parts']);
        $described = self::describeRules();
        foreach ($described ?: [['(no split set — each fee line is reported as it is)', '', '']] as $d) {
            fputcsv($out, $d);
        }
        fputcsv($out, []);
        fputcsv($out, ['BY ITEM']);
        fputcsv($out, ['Item', 'Billed', 'Paid', 'Owing', 'Students billed', 'Paid in full', 'Part paid', 'Not paid']);
        foreach ($report['items'] ?? [] as $i) {
            fputcsv($out, [$i['item'], $i['billed'], $i['paid'], $i['owing'], $i['students'], $i['paid_in_full'], $i['part_paid'], $i['not_paid']]);
        }
        fputcsv($out, []);
        fputcsv($out, ['BY STUDENT']);
        $head = ['Student', 'Admission No.', 'Class'];
        foreach ($report['parts'] as $p) {
            array_push($head, "{$p} billed", "{$p} paid", "{$p} owing");
        }
        array_push($head, 'Total billed', 'Total paid', 'Total owing');
        fputcsv($out, $head);
        foreach ($report['rows'] as $r) {
            $line = [$r['student'], $r['admission_number'], $r['class']];
            foreach ($report['parts'] as $p) {
                array_push($line, $r['billed'][$p] ?? 0, $r['paid'][$p] ?? 0, $r['owing'][$p] ?? 0);
            }
            array_push($line, array_sum($r['billed']), round(array_sum($r['paid']), 2), round(array_sum($r['owing']), 2));
            fputcsv($out, $line);
        }
        $t = ['TOTAL', '', ''];
        foreach ($report['parts'] as $p) {
            array_push($t, $report['totals']['billed'][$p] ?? 0, $report['totals']['paid'][$p] ?? 0, $report['totals']['owing'][$p] ?? 0);
        }
        array_push($t, array_sum($report['totals']['billed']), round(array_sum($report['totals']['paid']), 2), round(array_sum($report['totals']['owing']), 2));
        fputcsv($out, $t);
        rewind($out);

        return (string) stream_get_contents($out);
    }
}
