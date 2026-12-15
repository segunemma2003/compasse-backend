<?php

namespace App\Http\Controllers;

use App\Jobs\SendEmailJob;
use App\Modules\Financial\Models\Fee;
use App\Modules\Financial\Models\FeeItem;
use App\Modules\Financial\Models\FeeStructure;
use App\Modules\Financial\Models\Payment;
use App\Models\School;
use App\Models\SchoolBankAccount;
use App\Models\SchoolSignature;
use App\Models\Student;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class FeeController extends Controller
{
    /**
     * List fees
     */
    public function index(Request $request): JsonResponse|\Illuminate\Http\Response
    {
        try {
            // Fees of students deleted from the school are left off (they showed with no name).
            $query = Fee::with(['student', 'class', 'items'])->whereHas('student');

            if ($request->has('student_id')) {
                $query->where('student_id', $request->student_id);
            }

            if ($request->has('class_id')) {
                $query->where('class_id', $request->class_id);
            }

            if ($request->filled('status') && $request->status !== 'all') {
                // "Unpaid" means nothing paid yet: stored as pending (or overdue).
                match ($request->status) {
                    'unpaid' => $query->whereIn('status', ['pending', 'overdue'])->where('balance', '>', 0),
                    'outstanding' => $query->whereIn('status', ['pending', 'partial', 'overdue'])->where('balance', '>', 0),
                    default => $query->where('status', $request->status),
                };
            }

            if ($request->has('fee_type')) {
                $query->where('fee_type', $request->fee_type);
            }

            // The term or session chosen on the Finance page.
            if ($request->filled('term_id')) {
                $query->where('term_id', $request->term_id);
            } elseif ($request->filled('academic_year_id')) {
                $query->where('academic_year_id', $request->academic_year_id);
            }

            if ($request->filled('search')) {
                $s = $request->search;
                $query->whereHas('student', fn ($q) => \App\Support\NameSearch::apply($q, $s, ['first_name', 'last_name', 'middle_name', 'admission_number']));
            }

            // The whole list (every page) as a spreadsheet, with the filters on screen.
            if ($request->query('format') === 'csv') {
                return response(self::feesCsv($query->with(['student.class', 'student.arm'])->orderBy('class_id')->orderBy('student_id')->get()), 200, [
                    'Content-Type' => 'text/csv; charset=utf-8',
                    'Content-Disposition' => 'attachment; filename="invoices-' . now()->format('Y-m-d') . '.csv"',
                ]);
            }

            $fees = $query->orderBy('due_date', 'desc')
                ->paginate($request->get('per_page', 15))
                // The Finance table shows these (they were never sent, so names were blank).
                ->through(function ($fee) {
                    $st = $fee->student;
                    $fee->setAttribute('student_name', $st ? trim(implode(' ', array_filter([$st->first_name, $st->middle_name ?? null, $st->last_name]))) : '');
                    $fee->setAttribute('admission_number', $st?->admission_number);
                    $fee->setAttribute('class_name', $fee->class?->name ?? $st?->class?->name);

                    return $fee;
                });

            return response()->json($fees);
        } catch (\Exception $e) {
            report($e);
            return response()->json([
                'data' => [],
                'current_page' => 1,
                'per_page' => 15,
                'total' => 0
            ]);
        }
    }

    /** Every invoice line: student, class, term, items, amount, paid, balance and status. */
    private static function feesCsv($fees): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF"); // so Excel reads ₦ and accents correctly
        fputcsv($out, ['Student', 'Admission No.', 'Class', 'Session', 'Term', 'Fee', 'Items', 'Amount', 'Paid', 'Balance', 'Status', 'Due date']);
        $terms = \Illuminate\Support\Facades\DB::table('terms')->pluck('name', 'id');
        $years = \Illuminate\Support\Facades\DB::table('academic_years')->pluck('name', 'id');
        $tot = [0.0, 0.0, 0.0];
        foreach ($fees as $f) {
            $st = $f->student;
            $class = trim(($f->class?->name ?? $st?->class?->name ?? '') . ' ' . ($st?->arm?->name ?? ''));
            $items = collect($f->items ?? [])->map(fn ($i) => $i->name . ': ' . number_format((float) $i->amount, 2))->implode('; ');
            $paid = (float) ($f->amount_paid ?? 0);
            $bal = $f->getRemainingAmount();
            $status = ($f->status === 'pending' && $paid <= 0) ? 'unpaid' : (string) $f->status;
            fputcsv($out, [
                $st ? trim(implode(' ', array_filter([$st->first_name, $st->middle_name, $st->last_name]))) : '',
                $st?->admission_number, $class, $years[$f->academic_year_id] ?? '', $terms[$f->term_id] ?? '',
                $f->description ?: ucwords(str_replace('_', ' ', (string) $f->fee_type)), $items,
                (float) $f->amount, $paid, $bal, ucfirst($status), $f->due_date?->format('Y-m-d'),
            ]);
            $tot[0] += (float) $f->amount;
            $tot[1] += $paid;
            $tot[2] += $bal;
        }
        fputcsv($out, []);
        fputcsv($out, ['TOTAL (' . count($fees) . ' invoices)', '', '', '', '', '', '', $tot[0], $tot[1], $tot[2]]);
        rewind($out);

        return stream_get_contents($out);
    }

    /**
     * Get fee details
     */
    public function show($id): JsonResponse
    {
        $fee = Fee::with(['student', 'class', 'payments', 'items'])->find($id);

        if (!$fee) {
            return response()->json(['error' => 'Fee not found'], 404);
        }

        return response()->json([
            'fee' => $fee,
            'stats' => $fee->getStats()
        ]);
    }

    /**
     * The term a new fee belongs to when none is chosen: the term marked current, else the one
     * whose dates cover today, else the latest that has started (schools often forget to tick "current").
     */
    private function currentTermId(?School $school, $academicYearId): ?int
    {
        // Each school has its own database, so the ticked term is simply is_current (whatever its school_id).
        if ($id = $school?->getCurrentTerm()?->id ?? \App\Models\Term::where('is_current', true)->value('id')) {
            return (int) $id;
        }
        $q = fn () => \App\Models\Term::query()->when($academicYearId, fn ($t) => $t->where('academic_year_id', $academicYearId));
        $today = now()->toDateString();

        return ($q()->whereDate('start_date', '<=', $today)->whereDate('end_date', '>=', $today)->value('id'))
            ?? $q()->whereDate('start_date', '<=', $today)->orderByDesc('start_date')->value('id')
            ?? $q()->orderBy('start_date')->value('id');
    }

    /**
     * Create fee
     */
    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'finance.manage')) {
            return $denied;
        }

        $validator = Validator::make($request->all(), [
            'student_id' => 'required|exists:students,id',
            'fee_type' => 'required|string|max:100',
            'amount' => 'required_without:items|nullable|numeric|min:0',
            'items' => 'nullable|array|min:1',
            'items.*.name' => 'required_with:items|string|max:100',
            'items.*.amount' => 'required_with:items|numeric|min:0',
            'items.*.type' => 'nullable|in:add,deduct',
            'due_date' => 'required|date|after_or_equal:today',
            'description' => 'nullable|string',
            'class_id' => 'nullable|exists:classes,id',
            'academic_year_id' => 'nullable|exists:academic_years,id',
            'term_id' => 'nullable|exists:terms,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors()
            ], 422);
        }

        $school = School::find($request->school_id) ?? School::first();
        // The session of the term chosen (a past term's fees belong to its own session).
        $academicYearId = $request->academic_year_id
            ?? ($request->filled('term_id') ? \Illuminate\Support\Facades\DB::table('terms')->where('id', $request->term_id)->value('academic_year_id') : null)
            ?? $school?->getCurrentAcademicYear()?->id;
        $termId = $request->term_id ?? $this->currentTermId($school, $academicYearId ?? null);
        if (! $termId && \Illuminate\Support\Facades\Schema::hasColumn('fees', 'term_id')) {
            return response()->json(['error' => 'No term found. Add the terms under Academics → Terms (and tick the current one), then try again.'], 422);
        }

        if (! $academicYearId) {
            return response()->json([
                'error' => 'No academic year set. Set a current academic year, or pass academic_year_id explicitly.',
            ], 422);
        }

        // Lines can add (tuition, uniform…) or deduct (discount, credit, scholarship); the total due is worked out.
        $items = $this->signedItems($request->input('items'));
        $amount = $items ? array_sum(array_column($items, 'amount')) : (float) $request->amount;
        if ($amount < 0) {
            return response()->json(['error' => 'Deductions are more than the charges — the total can\'t be below zero.'], 422);
        }

        $fee = Fee::create([
            'school_id' => $school?->id ?? 1,
            'student_id' => $request->student_id,
            'class_id' => $request->class_id ?: \App\Models\Student::where('id', $request->student_id)->value('class_id'),
            'fee_type' => $request->fee_type,
            'amount' => $amount,
            // fees.balance is NOT NULL with no default — Fee::create() never
            // set it here, so every single fee creation 500'd under MySQL
            // strict mode ("Field 'balance' doesn't have a default value").
            // Set explicitly rather than relying solely on the migration's
            // new column default, since a fee's real starting balance is
            // its full amount (amount_paid is 0 until pay() runs).
            'amount_paid' => 0,
            'balance' => $amount,
            'due_date' => $request->due_date,
            'description' => $request->description,
            'academic_year_id' => $academicYearId,
            'term_id' => $termId,
            'status' => 'pending',
            'is_customized' => (bool) $items,
        ]);

        if ($items) {
            foreach ($items as $item) {
                $fee->items()->create(['name' => $item['name'], 'amount' => $item['amount']]);
            }
        }

        // The invoice (PDF) goes to the parents unless the bursar unticked "Email invoice".
        $emailed = $request->boolean('send_invoice', true) ? \App\Support\FeeDocuments::emailInvoice($fee) : 0;

        return response()->json([
            'message' => 'Fee created successfully' . ($emailed ? " — invoice emailed to {$emailed} parent(s)" : ''),
            'fee' => $fee->load('items'),
            'invoice_emailed_to' => $emailed,
        ], 201);
    }

    /**
     * Update fee
     */
    public function update(Request $request, $id): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'finance.manage')) {
            return $denied;
        }
        // Role Access → "Edit or cancel invoices": who may change an invoice once issued.
        if ($denied = $this->requireCapability($request, 'finance.edit_invoices')) {
            return $denied;
        }

        $fee = Fee::find($id);

        if (!$fee) {
            return response()->json(['error' => 'Fee not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'amount' => 'sometimes|numeric|min:0',
            'items' => 'nullable|array|min:1',
            'items.*.name' => 'required_with:items|string|max:100',
            'items.*.amount' => 'required_with:items|numeric|min:0',
            'items.*.type' => 'nullable|in:add,deduct',
            'due_date' => 'sometimes|date',
            'description' => 'nullable|string',
            'status' => 'sometimes|in:pending,paid,overdue,cancelled',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors()
            ], 422);
        }

        $fee->update($request->only(['amount', 'due_date', 'description', 'status']));

        // Editing this student's breakdown directly detaches them from further
        // class-wide fee-structure updates — this student's own edit wins from
        // here on, even if the class plan changes later.
        if ($request->has('items')) {
            $signed = $this->signedItems($request->input('items'));
            if (array_sum(array_column($signed, 'amount')) < 0) {
                return response()->json(['error' => 'Deductions are more than the charges — the total can\'t be below zero.'], 422);
            }
            $request->merge(['items' => $signed]);
            $fee->items()->delete();
            foreach ($request->input('items') as $item) {
                $fee->items()->create(['name' => $item['name'], 'amount' => $item['amount']]);
            }
            $fee->update([
                'amount' => array_sum(array_column($request->input('items'), 'amount')),
                'is_customized' => true,
            ]);
        }

        return response()->json([
            'message' => 'Fee updated successfully',
            'fee' => $fee->fresh('items')
        ]);
    }

    /**
     * Delete fee
     */
    public function destroy(Request $request, $id): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'finance.manage')) {
            return $denied;
        }

        $fee = Fee::find($id);

        if (!$fee) {
            return response()->json(['error' => 'Fee not found'], 404);
        }

        if ($fee->payments()->exists()) {
            return response()->json([
                'error' => 'Cannot delete fee',
                'message' => 'Fee has associated payments. Please remove them first.'
            ], 422);
        }

        $fee->delete();

        return response()->json([
            'message' => 'Fee deleted successfully'
        ]);
    }

    /**
     * Pay fee
     */
    public function pay(Request $request, $id): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'finance.manage')) {
            return $denied;
        }

        $fee = Fee::find($id);

        if (!$fee) {
            return response()->json(['error' => 'Fee not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'amount' => 'required|numeric|min:0|max:' . $fee->getRemainingAmount(),
            'payment_method' => 'required|in:cash,bank_transfer,card,online',
            'payment_reference' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors()
            ], 422);
        }

        $payment = \App\Modules\Financial\Models\Payment::create([
            'school_id' => $fee->school_id,
            'student_id' => $fee->student_id,
            'fee_id' => $fee->id,
            'amount' => $request->amount,
            'payment_method' => $request->payment_method,
            // payment_reference is NOT NULL and unique — most cash/bank
            // payments never come with an external reference, and passing
            // null through crashed the insert outright. Generate one when
            // the caller didn't supply it.
            'payment_reference' => $request->payment_reference ?: \App\Modules\Financial\Models\Payment::generateReference($fee->school_id),
            'payment_date' => $request->filled('payment_date') ? $request->payment_date : now(),
            // payments.status is an enum of pending/confirmed/failed/refunded
            // — 'successful' isn't a real value, so this insert always threw
            // a "Data truncated for column 'status'" error under strict
            // mode. Every attempt to record a payment against a fee failed.
            'status' => 'confirmed',
            'notes' => $request->notes,
        ]);

        // Apply the payment to the fee's own running totals. Every other
        // read path in this controller (summary(), feeBreakdown(),
        // feeVoucher()) reads fees.amount_paid/balance directly via raw SQL
        // rather than deriving them from the payments table, so this fee
        // row is the actual source of truth those rely on — leaving it
        // unmodified (as before) meant a fee never reflected a payment at
        // all: it stayed "unpaid" for reminders/reports, and a second
        // payment could re-use the original max() bound above and overpay it.
        $newAmountPaid = round((float) $fee->amount_paid + (float) $request->amount, 2);
        $newBalance = max(0, round((float) $fee->amount - $newAmountPaid, 2));
        $fee->update([
            'amount_paid' => $newAmountPaid,
            'balance' => $newBalance,
            'status' => $newBalance <= 0 ? 'paid' : 'partial',
        ]);

        $emailed = $request->boolean('send_receipt', true) ? \App\Support\FeeDocuments::emailReceipt($payment) : 0;

        return response()->json([
            'message' => 'Payment processed successfully' . ($emailed ? " — receipt emailed to {$emailed} parent(s)" : ''),
            'payment' => $payment,
            'fee' => $fee->fresh(),
            'receipt_emailed_to' => $emailed,
        ], 201);
    }

    /** Fee lines with deductions stored as negative amounts. */
    private function signedItems(?array $items): array
    {
        return array_map(fn ($i) => [
            'name' => $i['name'],
            'amount' => (($i['type'] ?? 'add') === 'deduct' ? -1 : 1) * abs((float) $i['amount']),
        ], $items ?? []);
    }

    /** Fee lines a school typically bills; the template has a column for each (blank = not charged). */
    private const IMPORT_LINES = ['Tuition', 'Development Levy', 'Books', 'Uniform', 'Lesson Fee', 'Discount (deduct)'];

    /**
     * GET /financial/fees/import-template?class_id= — a CSV with each student (admission number and
     * name) and a column per fee line, ready to fill in and upload.
     */
    public function importTemplate(Request $request): \Illuminate\Http\Response|JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'finance.manage')) {
            return $denied;
        }
        $students = \App\Models\Student::query()->where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))
            ->when($request->filled('class_id'), fn ($q) => $q->where('class_id', (int) $request->class_id))
            ->when($request->filled('class_id') && $request->filled('arm_id'), fn ($q) => $q->where('arm_id', (int) $request->arm_id))
            ->orderBy('first_name')->orderBy('last_name')->get(['admission_number', 'first_name', 'last_name', 'class_id']);
        $classes = \Illuminate\Support\Facades\DB::table('classes')->pluck('name', 'id');

        $out = fopen('php://temp', 'r+');
        fputcsv($out, array_merge(['Admission Number', 'Student Name', 'Class', 'Fee Type'], self::IMPORT_LINES, ['Due Date', 'Note']), ',', '"', '');
        foreach ($students as $st) {
            fputcsv($out, array_merge([$st->admission_number, trim("{$st->first_name} {$st->last_name}"), $classes[$st->class_id] ?? '', 'School Fees'],
                array_fill(0, count(self::IMPORT_LINES), ''), ['', '']), ',', '"', '');
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);
        $cls = $request->filled('class_id') ? preg_replace('/[^A-Za-z0-9]+/', '-', (string) ($classes[(int) $request->class_id] ?? 'class')) : 'all';

        return response("\xEF\xBB\xBF" . $csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"fees-{$cls}.csv\""]);
    }

    /**
     * POST /financial/fees/import {file, due_date?, send_invoice?} — fees for many students from an
     * Excel / CSV sheet: one row per student ("Admission Number" or the exact "Student Name"), a
     * "Fee Type", then any amount columns as the fee's lines (Tuition, Uniform…; a column named
     * Discount / Less / Scholarship / Waiver / Credit, or a negative amount, is taken off), optional
     * "Due Date" and "Note". Each row goes through the same rules as Assign Fee.
     */
    public function import(Request $request): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'finance.manage')) {
            return $denied;
        }
        $request->validate([
            'file' => 'required|file|max:10240|mimes:csv,txt,xlsx,xls',
            'due_date' => 'nullable|date',
            'fee_type' => 'nullable|string|max:100',
            'send_invoice' => 'nullable|boolean',
            'mapping' => 'nullable|string',
            'term_id' => 'nullable|integer|exists:terms,id',
        ]);
        $rows = \App\Support\SpreadsheetRows::read($request->file('file')->getRealPath(), $request->file('file')->getClientOriginalExtension());
        // The school's own sheet: heading row found, columns matched (as confirmed in the preview).
        [$rows] = \App\Support\SpreadsheetMapping::rowsFor('fees', $rows, $request->input('mapping'));
        if (count($rows) < 2) {
            return response()->json(['error' => 'The sheet is empty — it needs a header row and one row per student.'], 422);
        }
        $norm = fn ($h) => strtolower(trim(preg_replace('/\s+/', ' ', (string) $h)));
        $headers = array_map($norm, array_shift($rows));
        $find = function (array $names) use ($headers) {
            foreach ($headers as $i => $h) {
                if (in_array($h, $names, true)) {
                    return $i;
                }
            }

            return null;
        };
        $admCol = $find(['admission number', 'admission no', 'admission no.', 'adm no', 'reg no', 'student id']);
        $nameCol = $find(['student name', 'name', 'student', 'full name', "student's name", 'pupil name', 'names']);
        // No single name column, but Surname / First name / Other names columns: read them together.
        $nameParts = $nameCol === null
            ? array_keys(array_filter($headers, fn ($h) => (bool) preg_match('/^(sur ?name|first ?name|last ?name|other ?names?|middle ?name|given ?names?)$/', $h)))
            : [];
        $classCol = $find(['class']);
        $typeCol = $find(['fee type', 'type', 'fee']);
        $dueCol = $find(['due date', 'due']);
        $noteCol = $find(['note', 'notes', 'description', 'remark']);
        if ($nameParts) {
            $nameCol = $nameParts[0];
            foreach ($rows as $k => $r) {
                $rows[$k][$nameCol] = trim(implode(' ', array_map(fn ($i) => trim((string) ($r[$i] ?? '')), $nameParts)));
            }
        }
        if ($admCol === null && $nameCol === null) {
            return response()->json(['error' => 'The sheet needs an "Admission Number" (or "Student Name") column. Download the template to see the layout.'], 422);
        }
        $lineCols = [];
        foreach ($headers as $i => $h) {
            if ($h === '' || in_array($i, [$admCol, $nameCol, $classCol, $typeCol, $dueCol, $noteCol, ...$nameParts], true) || in_array($h, ['s/n', 'sn', 'total', 'amount paid', 'balance'], true)) {
                continue;
            }
            $label = trim(preg_replace('/\((deduct|less|minus|-)\)/i', '', $h));
            $lineCols[$i] = ['name' => ucwords($label ?: $h), 'deduct' => (bool) preg_match('/discount|deduct|less|scholarship|waiver|credit|rebate/', $h)];
        }
        if (! $lineCols) {
            return response()->json(['error' => 'Add at least one amount column (e.g. Tuition).'], 422);
        }

        $cols = array_values(array_intersect(['id', 'admission_number', 'first_name', 'last_name', 'middle_name', 'class_id'], \Illuminate\Support\Facades\Schema::getColumnListing('students')));
        $students = \App\Models\Student::get($cols);
        $byAdm = $students->filter(fn ($s) => $s->admission_number)->keyBy(fn ($s) => strtolower(preg_replace('/\s+/', '', $s->admission_number)));
        $classIds = \Illuminate\Support\Facades\DB::table('classes')->pluck('id', 'name')->mapWithKeys(fn ($id, $n) => [strtolower(preg_replace('/\s+/', ' ', trim($n))) => $id]);
        $money = fn ($v) => (float) preg_replace('/[^0-9.\-]/', '', (string) $v);
        $date = function ($v) {
            $v = trim((string) $v);
            if ($v === '') {
                return null;
            }
            if (is_numeric($v) && (float) $v > 20000) {   // Excel day number
                return \Carbon\Carbon::create(1899, 12, 30)->addDays((int) $v)->toDateString();
            }
            foreach (['d/m/Y', 'd-m-Y', 'Y-m-d', 'd/m/y', 'j/n/Y'] as $f) {
                try {
                    return \Carbon\Carbon::createFromFormat($f, $v)->toDateString();
                } catch (\Throwable) {
                }
            }
            try {
                return \Carbon\Carbon::parse($v)->toDateString();
            } catch (\Throwable) {
                return null;
            }
        };

        $created = 0;
        $total = 0.0;
        $errors = [];
        foreach ($rows as $n => $row) {
            $line = $n + 2;
            $adm = $admCol !== null ? strtolower(preg_replace('/\s+/', '', (string) ($row[$admCol] ?? ''))) : '';
            $name = $nameCol !== null ? trim((string) ($row[$nameCol] ?? '')) : '';
            $student = $adm !== '' ? ($byAdm[$adm] ?? null) : null;
            if (! $student && $name !== '') {
                // Names in any order, with or without the middle name ("OBI Ada", "Ada Chioma Obi").
                $cls = $classCol !== null ? ($classIds[strtolower(preg_replace('/\s+/', ' ', trim((string) ($row[$classCol] ?? ''))))] ?? null) : null;
                [$student, $problem] = \App\Support\NameSearch::match($students, $name, $cls);
                if ($problem) {
                    $errors[] = ['row' => $line, 'message' => $problem];
                    continue;
                }
            }
            if (! $student) {
                $errors[] = ['row' => $line, 'message' => 'No student found for "' . trim(($admCol !== null ? ($row[$admCol] ?? '') : '') . ' ' . ($nameCol !== null ? ($row[$nameCol] ?? '') : '')) . '".'];
                continue;
            }
            $items = [];
            foreach ($lineCols as $i => $l) {
                $amt = $money($row[$i] ?? '');
                if ($amt != 0.0) {
                    $items[] = ['name' => $l['name'], 'amount' => abs($amt), 'type' => ($l['deduct'] || $amt < 0) ? 'deduct' : 'add'];
                }
            }
            if (! $items) {
                continue;   // nothing billed on this row
            }
            $due = $dueCol !== null ? $date($row[$dueCol] ?? '') : null;
            $due ??= $request->input('due_date') ?: now()->addDays(14)->toDateString();
            $sub = Request::create('/', 'POST', [
                'student_id' => $student->id,
                'fee_type' => trim((string) ($typeCol !== null ? ($row[$typeCol] ?? '') : '')) ?: ($request->input('fee_type') ?: 'School Fees'),
                'items' => $items,
                'due_date' => $due,
                'description' => $noteCol !== null ? (trim((string) ($row[$noteCol] ?? '')) ?: null) : null,
                'send_invoice' => $request->boolean('send_invoice'),
                // The term (and its session) chosen for the upload; none = the current term.
                'term_id' => $request->input('term_id') ?: null,
            ]);
            $sub->setUserResolver(fn () => $request->user());
            $res = $this->store($sub);
            if ($res->getStatusCode() === 201) {
                $created++;
                $total += (float) ($res->getData(true)['fee']['amount'] ?? 0);
            } else {
                $d = $res->getData(true);
                $msg = $d['error'] ?? ($d['message'] ?? 'Could not create the fee');
                if (! empty($d['messages'])) {
                    $msg .= ': ' . collect($d['messages'])->flatten()->implode(' ');
                }
                $errors[] = ['row' => $line, 'message' => trim("{$student->first_name} {$student->last_name}") . ' — ' . $msg];
            }
        }

        return response()->json([
            'message' => "{$created} fee(s) created" . ($created ? ' — ₦' . number_format($total, 2) . ' billed' : '') . ($errors ? ', ' . count($errors) . ' row(s) need attention' : ''),
            'created' => $created, 'errors' => $errors,
        ]);
    }

    /** POST /financial/fees/import-preview {file, header_row?} — what each column of the school's sheet looks like. */
    public function importPreview(Request $request): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'finance.manage')) {
            return $denied;
        }
        $request->validate(['file' => 'required|file|max:10240|mimes:csv,txt,xlsx,xls', 'header_row' => 'nullable|integer|min:0']);
        $rows = \App\Support\SpreadsheetRows::read($request->file('file')->getRealPath(), $request->file('file')->getClientOriginalExtension());
        if (count($rows) < 2) {
            return response()->json(['error' => 'The sheet looks empty.'], 422);
        }

        return response()->json(\App\Support\SpreadsheetMapping::preview('fees', $rows, $request->filled('header_row') ? (int) $request->header_row : null));
    }

    /** GET /financial/fees/{fee}/invoice — printable invoice for one fee (staff and the student's family). */
    public function printFeeInvoice(Request $request, int $fee): \Illuminate\Http\Response
    {
        $fee = Fee::find($fee);
        if (! $fee) {
            return response('<h2>Fee not found</h2>', 404)->header('Content-Type', 'text/html');
        }
        if (! $this->studentWithinScope($request->user(), (int) $fee->student_id)) {
            return response('<h2>You may not view this invoice.</h2>', 403)->header('Content-Type', 'text/html');
        }

        $html = \App\Support\FeeDocuments::invoiceHtml($fee);
        if ($request->query('format') === 'pdf') {
            return \App\Support\FeeDocuments::pdfResponse($html, \App\Support\FeeDocuments::invoiceNumber($fee) . '.pdf');
        }

        return response(\App\Support\SchoolColor::apply($html), 200)->header('Content-Type', 'text/html; charset=utf-8');
    }

    /** POST /financial/fees/{fee}/send-invoice — email the invoice PDF to the parents again. */
    public function sendFeeInvoice(Request $request, int $fee): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'finance.manage')) {
            return $denied;
        }
        $fee = Fee::find($fee);
        if (! $fee) {
            return response()->json(['error' => 'Fee not found'], 404);
        }
        $sent = \App\Support\FeeDocuments::emailInvoice($fee);

        return $sent
            ? response()->json(['message' => "Invoice emailed to {$sent} parent(s)."])
            : response()->json(['error' => 'No parent email address found for this student. Add one on the Parents page.'], 422);
    }

    /**
     * Get student fees
     */
    public function getStudentFees(Request $request, $studentId): JsonResponse
    {
        if (! $this->studentWithinScope($request->user(), (int) $studentId)) {
            return $this->forbiddenResponse('You may not view this student\'s fees.');
        }

        $fees = Fee::where('student_id', $studentId)
            ->with(['class', 'items'])
            ->orderBy('due_date', 'desc')
            ->get();

        return response()->json([
            'student_id' => $studentId,
            'fees' => $fees
        ]);
    }

    /**
     * List fee structures (class fee plans), each with its line-item breakdown.
     */
    public function getFeeStructure(Request $request): JsonResponse
    {
        $school = School::find($request->school_id) ?? School::first();

        $query = FeeStructure::with(['items', 'class'])
            ->where('school_id', $school?->id ?? 1)
            ->withCount('fees');

        if ($request->filled('class_id')) {
            $query->where('class_id', $request->class_id);
        }
        if ($request->filled('academic_year_id')) {
            $query->where('academic_year_id', $request->academic_year_id);
        }
        if ($request->filled('term_id')) {
            $query->where('term_id', $request->term_id);
        }

        return response()->json(['fee_structures' => $query->orderByDesc('id')->get()]);
    }

    /**
     * One fee structure with its breakdown and how many students it's applied to.
     */
    public function showFeeStructure($id): JsonResponse
    {
        $structure = FeeStructure::with(['items', 'class'])->withCount('fees')->find($id);
        if (! $structure) {
            return response()->json(['error' => 'Fee structure not found'], 404);
        }

        return response()->json(['fee_structure' => $structure]);
    }

    /**
     * Create a class fee plan: a named breakdown (e.g. Tuition + Sports + PTA)
     * whose sum becomes each student's fee amount. Applies immediately to
     * every student in the given class(es)/arm(s), generating one `fees` row
     * (with a matching item-for-item breakdown) per student.
     */
    public function createFeeStructure(Request $request): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'finance.manage')) {
            return $denied;
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:150',
            'items' => 'required|array|min:1',
            'items.*.name' => 'required|string|max:100',
            'items.*.amount' => 'required|numeric|min:0',
            'class_ids' => 'required|array|min:1',
            'class_ids.*' => 'exists:classes,id',
            'arm_ids' => 'nullable|array',
            'arm_ids.*' => 'exists:arms,id',
            'due_date' => 'nullable|date',
            'description' => 'nullable|string',
            'is_mandatory' => 'nullable|boolean',
            'academic_year_id' => 'nullable|exists:academic_years,id',
            'term_id' => 'nullable|exists:terms,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors()
            ], 422);
        }

        $school = School::find($request->school_id) ?? School::first();
        // The session of the term chosen (a past term's fees belong to its own session).
        $academicYearId = $request->academic_year_id
            ?? ($request->filled('term_id') ? \Illuminate\Support\Facades\DB::table('terms')->where('id', $request->term_id)->value('academic_year_id') : null)
            ?? $school?->getCurrentAcademicYear()?->id;
        $termId = $request->term_id ?? $this->currentTermId($school, $academicYearId ?? null);
        if (! $termId && \Illuminate\Support\Facades\Schema::hasColumn('fees', 'term_id')) {
            return response()->json(['error' => 'No term found. Add the terms under Academics → Terms (and tick the current one), then try again.'], 422);
        }

        if (! $academicYearId) {
            return response()->json([
                'error' => 'No academic year set. Set a current academic year, or pass academic_year_id explicitly.',
            ], 422);
        }

        $totalAmount = array_sum(array_column($request->items, 'amount'));
        $dueDate = $request->due_date ?? now()->addMonth();
        $studentsCreated = 0;
        $structures = [];

        DB::beginTransaction();
        try {
            foreach ($request->class_ids as $classId) {
                $structure = FeeStructure::create([
                    'school_id' => $school?->id ?? 1,
                    'name' => $request->name,
                    'class_id' => $classId,
                    'arm_id' => $request->filled('arm_ids') && count($request->arm_ids) === 1 ? $request->arm_ids[0] : null,
                    'academic_year_id' => $academicYearId,
                    'term_id' => $termId,
                    'total_amount' => $totalAmount,
                    'due_date' => $dueDate,
                    'description' => $request->description,
                    'is_mandatory' => $request->boolean('is_mandatory', true),
                    'status' => 'active',
                ]);

                foreach ($request->items as $item) {
                    $structure->items()->create(['name' => $item['name'], 'amount' => $item['amount']]);
                }

                $studentQuery = Student::where('class_id', $classId);
                if ($request->filled('arm_ids') && count($request->arm_ids) > 0) {
                    $studentQuery->whereIn('arm_id', $request->arm_ids);
                }

                foreach ($studentQuery->pluck('id') as $studentId) {
                    $fee = Fee::create([
                        'school_id' => $school?->id ?? 1,
                        'student_id' => $studentId,
                        'class_id' => $classId,
                        'fee_structure_id' => $structure->id,
                        'fee_type' => $request->name,
                        'amount' => $totalAmount,
                        // Same "balance has no default" crash as store()
                        // above, hit here on every single "Assign Fee by
                        // Class" attempt, for every school, since launch.
                        'amount_paid' => 0,
                        'balance' => $totalAmount,
                        'due_date' => $dueDate,
                        'description' => $request->description,
                        'academic_year_id' => $academicYearId,
                        'term_id' => $termId,
                        'status' => 'pending',
                    ]);

                    foreach ($request->items as $item) {
                        $fee->items()->create(['name' => $item['name'], 'amount' => $item['amount']]);
                    }

                    $studentsCreated++;
                }

                $structures[] = $structure;
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['error' => 'Failed to create fee structure', 'message' => $e->getMessage()], 500);
        }

        return response()->json([
            'message' => 'Fee structure created successfully',
            'fee_structures' => $structures,
            'fees_created' => $studentsCreated,
        ], 201);
    }

    /**
     * Update a fee structure's breakdown. Propagates the new items/total to
     * every student fee still linked to this plan — except ones that have
     * been individually customized (Fee::is_customized), which keep their
     * own breakdown untouched.
     */
    public function updateFeeStructure(Request $request, $id): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'finance.manage')) {
            return $denied;
        }

        $structure = FeeStructure::find($id);
        if (! $structure) {
            return response()->json(['error' => 'Fee structure not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|string|max:150',
            'items' => 'sometimes|array|min:1',
            'items.*.name' => 'required_with:items|string|max:100',
            'items.*.amount' => 'required_with:items|numeric|min:0',
            'items.*.type' => 'nullable|in:add,deduct',
            'due_date' => 'nullable|date',
            'description' => 'nullable|string',
            'status' => 'sometimes|in:active,inactive',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors()
            ], 422);
        }

        DB::beginTransaction();
        try {
            $structure->update($request->only(['name', 'due_date', 'description', 'status']));

            $items = $request->input('items');
            if ($items) {
                $structure->items()->delete();
                foreach ($items as $item) {
                    $structure->items()->create(['name' => $item['name'], 'amount' => $item['amount']]);
                }
                $totalAmount = array_sum(array_column($items, 'amount'));
                $structure->update(['total_amount' => $totalAmount]);

                $linkedFees = Fee::where('fee_structure_id', $structure->id)
                    ->where('is_customized', false)
                    ->get();

                foreach ($linkedFees as $fee) {
                    $fee->items()->delete();
                    foreach ($items as $item) {
                        $fee->items()->create(['name' => $item['name'], 'amount' => $item['amount']]);
                    }
                    $fee->update([
                        'amount' => $totalAmount,
                        'fee_type' => $structure->name,
                        'due_date' => $structure->due_date ?? $fee->due_date,
                    ]);
                }
            } elseif ($request->filled('due_date') || $request->filled('name')) {
                Fee::where('fee_structure_id', $structure->id)
                    ->where('is_customized', false)
                    ->update(array_filter([
                        'due_date' => $request->due_date,
                        'fee_type' => $request->name,
                    ]));
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['error' => 'Failed to update fee structure', 'message' => $e->getMessage()], 500);
        }

        return response()->json([
            'message' => 'Fee structure updated successfully',
            'fee_structure' => $structure->fresh(['items']),
        ]);
    }

    /**
     * Delete a fee structure. Refuses if any linked student fee already has
     * a payment recorded against it — settle or reassign those first.
     */
    public function destroyFeeStructure(Request $request, $id): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'finance.manage')) {
            return $denied;
        }

        $structure = FeeStructure::find($id);
        if (! $structure) {
            return response()->json(['error' => 'Fee structure not found'], 404);
        }

        $hasPayments = Fee::where('fee_structure_id', $structure->id)
            ->whereHas('payments')
            ->exists();

        if ($hasPayments) {
            return response()->json([
                'error' => 'Cannot delete fee structure',
                'message' => 'One or more students linked to this plan already have payments recorded.',
            ], 422);
        }

        DB::transaction(function () use ($structure) {
            // Fees still following the plan are deleted with it; a student whose
            // fee was individually customized keeps their own edited bill.
            Fee::where('fee_structure_id', $structure->id)->where('is_customized', false)->delete();
            Fee::where('fee_structure_id', $structure->id)->update(['fee_structure_id' => null]);
            $structure->delete();
        });

        return response()->json(['message' => 'Fee structure deleted successfully']);
    }

    /**
     * Return a print-ready HTML fee voucher (demand notice) for a student.
     *
     * GET /fees/voucher/{studentId}
     *
     * Shows all outstanding fees for the student, school logo, and signatures.
     * Opens in a new tab; browser print dialog triggered automatically.
     */
    public function feeVoucher(Request $request, $studentId): Response
    {
        if (! $this->studentWithinScope($request->user(), (int) $studentId)) {
            return response('<h2>You may not view this student\'s fee voucher.</h2>', 403)->header('Content-Type', 'text/html');
        }

        $school  = $request->attributes->get('school') ?? School::first();
        $student = Student::with(['class', 'user'])->find($studentId);

        if (! $student) {
            return response('<h2>Student not found</h2>', 404)->header('Content-Type', 'text/html');
        }

        $fees = Fee::where('student_id', $studentId)
            ->with(['term', 'academicYear'])
            ->orderBy('due_date')
            ->get();

        $signatures = $school ? SchoolSignature::activeForSchool($school->id) : collect();
        $logoHtml   = $school?->logo
            ? '<img src="' . e($school->logo) . '" style="max-height:70px;max-width:160px;" alt="logo">'
            : '<div style="font-size:22px;font-weight:bold;">' . e($school?->name ?? 'School') . '</div>';

        $schoolName  = e($school?->name ?? 'School');
        $schoolAddr  = e($school?->address ?? '');
        $schoolPhone = e($school?->phone ?? '');
        $schoolEmail = e($school?->email ?? '');

        $studentName  = e($student->full_name ?? ($student->first_name . ' ' . $student->last_name));
        $admission    = e($student->admission_number ?? '');
        $className    = e($student->class?->name ?? '—');

        $totalFees       = 0;
        $totalPaid       = 0;
        $feeRows         = '';

        foreach ($fees as $fee) {
            $feeType  = e(ucwords(str_replace('_', ' ', $fee->fee_type)));
            $term     = e($fee->term?->name ?? '—');
            $year     = e($fee->academicYear?->year ?? '—');
            $amount   = number_format($fee->amount, 2);
            $paid     = number_format($fee->amount_paid ?? 0, 2);
            $balance  = number_format(max((float)$fee->amount - (float)($fee->amount_paid ?? 0), 0), 2);
            $due      = $fee->due_date ? date('d M Y', strtotime($fee->due_date)) : '—';
            $status   = e(ucfirst($fee->status ?? 'pending'));
            $color    = match(strtolower($fee->status ?? '')) {
                'paid' => '#16a34a', 'overdue' => '#dc2626', default => '#2563eb',
            };

            $totalFees += (float) $fee->amount;
            $totalPaid += (float) ($fee->amount_paid ?? 0);

            $feeRows .= "<tr>
              <td>{$feeType}</td><td>{$term} / {$year}</td>
              <td style='text-align:right;'>₦{$amount}</td>
              <td style='text-align:right;color:#16a34a;'>₦{$paid}</td>
              <td style='text-align:right;font-weight:bold;'>₦{$balance}</td>
              <td>{$due}</td>
              <td><span style='padding:2px 8px;border-radius:10px;font-size:10px;font-weight:bold;color:#fff;background:{$color};'>{$status}</span></td>
            </tr>";
        }

        $totalBalance = number_format(max($totalFees - $totalPaid, 0), 2);
        $totalFeesFmt = number_format($totalFees, 2);
        $totalPaidFmt = number_format($totalPaid, 2);
        $voucherNo    = 'VCH-' . strtoupper(substr(md5($studentId . date('Ymd')), 0, 8));

        // The school's invoice NOTE terms (Finance → Bank accounts & invoice notes), as on invoices.
        $terms = \App\Support\FinanceDocument::terms($school);
        // A short first line without a number ("NOTE") is the heading; the rest are the numbered terms.
        $heading = $terms && mb_strlen($terms[0]) <= 30 && ! preg_match('/^\d/', $terms[0]) ? array_shift($terms) : 'NOTE';
        $termsHtml = $terms
            ? '<div style="margin-top:18px;font-size:11px;"><b>' . e($heading) . '</b><ol style="margin:6px 0 0 18px;padding:0;">'
                . implode('', array_map(fn ($t) => '<li style="margin:2px 0;">' . e(preg_replace('/^\d+[.)]\s*/', '', $t)) . '</li>', $terms))
                . '</ol></div>'
            : '';

        // Signatures
        $sigHtml = '';
        foreach ($signatures as $role => $sig) {
            $sigName = e($sig->name);
            $sigRole = e(ucwords(str_replace('_', ' ', $role)));
            $sigUrl  = $sig->signature_url;
            $sigImg  = $sigUrl
                ? "<img src=\"{$sigUrl}\" style=\"max-height:55px;max-width:140px;\">"
                : '<div style="border-bottom:1px solid #333;width:140px;height:55px;"></div>';
            $sigHtml .= "<div style='text-align:center;min-width:160px;'>{$sigImg}<div style='font-size:11px;margin-top:4px;'>{$sigName}</div><div style='font-size:10px;color:#666;'>{$sigRole}</div></div>";
        }
        if (! $sigHtml) {
            $sigHtml = '<div style="border-bottom:1px solid #333;width:160px;height:55px;margin:auto;"></div><div style="font-size:11px;text-align:center;margin-top:4px;">Bursar / Accountant</div>';
        }

        $generated = date('d M Y, H:i');

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Fee Voucher – {$studentName}</title>
<style>
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body { font-family: Arial, sans-serif; font-size: 12px; color: #111; padding: 24px; }
  .header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 3px solid #1a3a6b; padding-bottom: 14px; margin-bottom: 18px; }
  .school-info p { font-size: 11px; color: #555; margin-top: 3px; }
  .voucher-title { text-align: right; }
  .voucher-title h1 { font-size: 20px; color: #1a3a6b; letter-spacing: 1px; }
  .voucher-title p { font-size: 11px; color: #666; margin-top: 3px; }
  .student-box { background: #f0f4ff; border-radius: 8px; padding: 12px 16px; margin-bottom: 18px; display: flex; gap: 40px; }
  .student-box div span { display: block; font-size: 10px; color: #888; text-transform: uppercase; }
  .student-box div strong { font-size: 13px; }
  table { width: 100%; border-collapse: collapse; margin-bottom: 18px; }
  th { background: #1a3a6b; color: #fff; padding: 8px 10px; text-align: left; font-size: 11px; }
  td { padding: 6px 10px; border-bottom: 1px solid #e5e7eb; font-size: 11px; }
  tr:nth-child(even) td { background: #f8faff; }
  .summary { margin-left: auto; width: 260px; margin-bottom: 16px; border: 1px solid #e5e7eb; border-radius: 8px; overflow: hidden; }
  .summary table { margin: 0; }
  .summary td { padding: 6px 12px; }
  .summary .outstanding td { background: #1a3a6b; color: #fff; font-weight: bold; font-size: 13px; }
  .signatures { display: flex; gap: 40px; flex-wrap: wrap; margin-top: 24px; padding-top: 14px; border-top: 1px solid #ddd; }
  .footer { margin-top: 12px; font-size: 10px; color: #888; }
  @media print { body { padding: 0; } @page { margin: 1.5cm; } }
</style>
</head>
<body>

<div class="header">
  <div class="school-info">
    {$logoHtml}
    <p>{$schoolAddr}</p>
    <p>{$schoolPhone} &nbsp;|&nbsp; {$schoolEmail}</p>
  </div>
  <div class="voucher-title">
    <h1>FEE VOUCHER</h1>
    <p>Ref: {$voucherNo}</p>
    <p>Date: {$generated}</p>
  </div>
</div>

<div class="student-box">
  <div><span>Student Name</span><strong>{$studentName}</strong></div>
  <div><span>Admission No.</span><strong>{$admission}</strong></div>
  <div><span>Class</span><strong>{$className}</strong></div>
</div>

<table>
  <thead>
    <tr>
      <th>Fee Type</th><th>Term / Year</th>
      <th style="text-align:right;">Amount</th>
      <th style="text-align:right;">Paid</th>
      <th style="text-align:right;">Balance</th>
      <th>Due Date</th><th>Status</th>
    </tr>
  </thead>
  <tbody>{$feeRows}</tbody>
</table>

<div class="summary">
  <table>
    <tr><td>Total Fees</td><td style="text-align:right;">₦{$totalFeesFmt}</td></tr>
    <tr><td>Total Paid</td><td style="text-align:right;color:#16a34a;">₦{$totalPaidFmt}</td></tr>
    <tr class="outstanding"><td>Outstanding</td><td style="text-align:right;">₦{$totalBalance}</td></tr>
  </table>
</div>

{$termsHtml}
<div class="signatures">{$sigHtml}</div>

<div class="footer">Generated on {$generated} &nbsp;|&nbsp; {$schoolName} &nbsp;|&nbsp; Voucher No: {$voucherNo}</div>

<script>window.onload = function() { window.print(); }</script>
</body>
</html>
HTML;

        return response(\App\Support\SchoolColor::apply($html), 200)->header('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * GET /financial/summary
     * Aggregate fee collection statistics for the Finance dashboard.
     */
    public function summary(Request $request): JsonResponse
    {
        try {
            // Counted the same way as the admin dashboard, so the two always agree: cancelled
            // fees are not expected, only confirmed payments are collected, and outstanding is
            // what is still owed on the fees themselves.
            // For a term (the current one unless another is chosen), a whole session, or every term
            // (scope=all). Every term together mixed First and Second term fees.
            $scope = [];
            $label = 'All terms';
            if ($request->filled('term_id')) {
                $scope = ['term_id' => (int) $request->term_id];
            } elseif ($request->filled('academic_year_id')) {
                $scope = ['academic_year_id' => (int) $request->academic_year_id];
            } elseif ($request->input('scope') !== 'all') {
                $cur = \Illuminate\Support\Facades\Schema::hasTable('terms') ? DB::table('terms')->where('is_current', true)->value('id') : null;
                if ($cur) {
                    $scope = ['term_id' => (int) $cur];
                }
            }
            if (! empty($scope['term_id'])) {
                $t = DB::table('terms')->leftJoin('academic_years', 'academic_years.id', '=', 'terms.academic_year_id')
                    ->where('terms.id', $scope['term_id'])->first(['terms.name', 'academic_years.name as year']);
                $label = trim(($t->name ?? 'Term') . ($t?->year ? ' · ' . $t->year : ''));
            } elseif (! empty($scope['academic_year_id'])) {
                $label = (DB::table('academic_years')->where('id', $scope['academic_year_id'])->value('name') ?? 'Session') . ' (whole session)';
            }
            $fig           = \App\Support\FinanceFigures::totals($scope);
            $total         = $fig['expected'];
            $collected     = $fig['collected'];
            $outstanding   = $fig['outstanding'];
            $rate          = $fig['collection_rate'];

            $studentStats  = Fee::where('status', '!=', 'cancelled')->whereHas('student')
                ->when(! empty($scope['term_id']), fn ($q) => $q->where('term_id', $scope['term_id']))
                ->when(empty($scope['term_id']) && ! empty($scope['academic_year_id']), fn ($q) => $q->where('academic_year_id', $scope['academic_year_id']))
                ->selectRaw('student_id, status, SUM(amount) as total, SUM(COALESCE(amount_paid,0)) as paid')
                ->groupBy('student_id', 'status')
                ->get()
                ->groupBy('student_id');

            $fullyPaid     = 0;
            $partiallyPaid = 0;
            $unpaid        = 0;
            foreach ($studentStats as $stuId => $rows) {
                $t = $rows->sum('total');
                $p = $rows->sum('paid');
                if ($p <= 0)       $unpaid++;
                elseif ($p >= $t)  $fullyPaid++;
                else               $partiallyPaid++;
            }

            return response()->json([
                'total_fees_expected'      => $total,
                'total_collected'          => $collected,
                'total_outstanding'        => $outstanding,
                'collected_this_term'      => $fig['collected_this_term'],
                'collected_this_month'     => $fig['collected_this_month'],
                'collection_rate'          => $rate,
                'total_discounts'          => 0,
                'total_students_with_fees' => $studentStats->count(),
                'students_fully_paid'      => $fullyPaid,
                'students_partially_paid'  => $partiallyPaid,
                'students_unpaid'          => $unpaid,
                'scope'                    => $scope ?: ['all' => true],
                'scope_label'              => $label,
            ]);
        } catch (\Exception $e) {
            report($e);
            return response()->json([
                'total_fees_expected' => 0, 'total_collected' => 0,
                'total_outstanding' => 0, 'collection_rate' => 0,
                'total_discounts' => 0, 'total_students_with_fees' => 0,
                'students_fully_paid' => 0, 'students_partially_paid' => 0, 'students_unpaid' => 0,
            ]);
        }
    }

    /**
     * GET /financial/fees/breakdown
     * Collection totals grouped by class, arm (section), and student.
     */
    public function feeBreakdown(Request $request): JsonResponse
    {
        try {
            // Each class as it is today: the students in it now (deleted students left out), and the
            // fees of those students (it showed 21 in NURSERY after two were deleted, 18 in RECEPTION of 20).
            $money = Fee::query()
                ->join('students', 'fees.student_id', '=', 'students.id')
                ->whereNull('students.deleted_at')->where('fees.status', '!=', 'cancelled')
                ->selectRaw('students.class_id,
                    COUNT(DISTINCT fees.student_id) as billed,
                    COALESCE(SUM(fees.amount),0) as expected,
                    COALESCE(SUM(COALESCE(fees.amount_paid,0)),0) as collected,
                    COALESCE(SUM(CASE WHEN fees.status IN (\'pending\',\'partial\',\'overdue\') THEN COALESCE(fees.balance, fees.amount - COALESCE(fees.amount_paid,0)) ELSE 0 END),0) as outstanding')
                ->groupBy('students.class_id')->get()->keyBy('class_id');
            $headcount = DB::table('students')->whereNull('deleted_at')->where(fn ($q) => $q->whereNull('status')->orWhere('status', 'active'))
                ->selectRaw('class_id, COUNT(*) as n')->groupBy('class_id')->pluck('n', 'class_id');
            $byClass = DB::table('classes')->orderBy('name')->get(['id', 'name'])->map(fn ($c) => (object) [
                'class_id' => $c->id, 'class_name' => $c->name,
                'students' => (int) ($headcount[$c->id] ?? 0),
                'billed' => (int) ($money[$c->id]->billed ?? 0),
                'expected' => (float) ($money[$c->id]->expected ?? 0),
                'collected' => (float) ($money[$c->id]->collected ?? 0),
                'outstanding' => (float) ($money[$c->id]->outstanding ?? 0),
            ])->filter(fn ($r) => $r->students > 0 || $r->expected > 0)->values();

            $byArm = Fee::query()
                ->join('students', 'fees.student_id', '=', 'students.id')
                ->whereNull('students.deleted_at')->where('fees.status', '!=', 'cancelled')
                ->leftJoin('arms', 'students.arm_id', '=', 'arms.id')
                ->join('classes', 'students.class_id', '=', 'classes.id')
                ->selectRaw('classes.name as class_name,
                    COALESCE(arms.name, \'All / No arm\') as arm_name,
                    COUNT(DISTINCT fees.student_id) as students,
                    COALESCE(SUM(fees.amount),0) as expected,
                    COALESCE(SUM(COALESCE(fees.amount_paid,0)),0) as collected')
                ->groupBy('classes.name', 'arms.name')
                ->orderBy('classes.name')
                ->orderBy('arm_name')
                ->get();

            $studentQuery = Fee::query()
                ->join('students', 'fees.student_id', '=', 'students.id')
                ->whereNull('students.deleted_at')->where('fees.status', '!=', 'cancelled')
                ->join('users', 'students.user_id', '=', 'users.id')
                ->join('classes', 'students.class_id', '=', 'classes.id')
                ->leftJoin('arms', 'students.arm_id', '=', 'arms.id')
                ->selectRaw('students.id as student_id, users.name as student_name,
                    classes.name as class_name,
                    COALESCE(arms.name, \'—\') as arm_name,
                    COALESCE(SUM(fees.amount),0) as expected,
                    COALESCE(SUM(COALESCE(fees.amount_paid,0)),0) as collected,
                    COALESCE(SUM(COALESCE(fees.balance, fees.amount - COALESCE(fees.amount_paid,0))),0) as outstanding')
                ->groupBy('students.id', 'users.name', 'classes.name', 'arms.name');

            if ($request->filled('class_id')) {
                $studentQuery->where('students.class_id', $request->class_id);
            }
            if ($request->filled('arm_id')) {
                $studentQuery->where('students.arm_id', $request->arm_id);
            }

            $byStudent = $studentQuery->orderBy('users.name')->limit(500)->get();

            return response()->json([
                'by_class'   => $byClass,
                'by_arm'     => $byArm,
                'by_student' => $byStudent,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'by_class' => [], 'by_arm' => [], 'by_student' => [],
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * GET /financial/revenue-chart
     * Monthly revenue for the last 12 months.
     */
    public function revenueChart(Request $request): JsonResponse
    {
        try {
            // Same figures as the dashboard: confirmed payments by the date they were paid.
            $months = array_map(fn ($m) => ['month' => $m['key'], 'label' => $m['month'], 'collected' => $m['amount'], 'payments' => $m['count']],
                \App\Support\FinanceFigures::monthly(12));

            return response()->json(['data' => $months]);
        } catch (\Exception $e) {
            return response()->json(['data' => []]);
        }
    }

    /**
     * GET /financial/fee-types
     * Returns distinct fee types in use (used for dropdowns).
     */
    public function feeTypes(Request $request): JsonResponse
    {
        try {
            $defaults = [
                ['id' => 'school_fees',  'name' => 'School Fees',      'amount' => 0, 'description' => null],
                ['id' => 'tuition',      'name' => 'Tuition Fee',      'amount' => 0, 'description' => null],
                ['id' => 'lesson',       'name' => 'Lesson Fee',       'amount' => 0, 'description' => 'Extra lessons / after-school lessons'],
                ['id' => 'library',      'name' => 'Library Fee',      'amount' => 0, 'description' => null],
                ['id' => 'lab',          'name' => 'Laboratory Fee',   'amount' => 0, 'description' => null],
                ['id' => 'sports',       'name' => 'Sports Fee',       'amount' => 0, 'description' => null],
                ['id' => 'development',  'name' => 'Development Levy', 'amount' => 0, 'description' => null],
                ['id' => 'pta',          'name' => 'PTA Levy',         'amount' => 0, 'description' => null],
                ['id' => 'examination',  'name' => 'Examination Fee',  'amount' => 0, 'description' => null],
                ['id' => 'boarding',     'name' => 'Boarding Fee',     'amount' => 0, 'description' => null],
                ['id' => 'uniform',      'name' => 'Uniform Fee',      'amount' => 0, 'description' => null],
                ['id' => 'other',        'name' => 'Other',            'amount' => 0, 'description' => null],
            ];

            // Also surface any custom types already in use
            $inUse = Fee::selectRaw('DISTINCT fee_type')->pluck('fee_type')->toArray();
            $defaultIds = array_column($defaults, 'id');
            foreach ($inUse as $type) {
                if (!in_array($type, $defaultIds)) {
                    $defaults[] = [
                        'id' => $type, 'name' => ucwords(str_replace('_', ' ', $type)),
                        'amount' => 0, 'description' => null,
                    ];
                }
            }

            return response()->json(['data' => $defaults]);
        } catch (\Exception $e) {
            return response()->json(['data' => []]);
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // Fee reminders
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Email a single fee's guardians (falling back to the student's own
     * email if there is no guardian on file) about the outstanding balance,
     * including the school's bank account details so they know where to pay.
     */
    public function remind(Request $request, int $fee): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'finance.manage')) {
            return $denied;
        }

        $fee = Fee::with('student.guardians')->find($fee);
        if (! $fee) {
            return response()->json(['error' => 'Fee not found'], 404);
        }

        if ((float) $fee->balance <= 0) {
            return response()->json(['error' => 'This fee has no outstanding balance to remind about.'], 422);
        }

        $sent = $this->sendFeeReminder($fee);

        if ($sent === 0) {
            return response()->json([
                'error' => 'No email address found for this student or their guardians.',
            ], 422);
        }

        return response()->json([
            'message' => "Reminder sent to {$sent} recipient(s).",
            'fee' => $fee->fresh(),
        ]);
    }

    /**
     * Email every guardian (or student, as a fallback) with an outstanding
     * balance. Accepts the same filters as index()/feeBreakdown() so a
     * school can remind "everyone in JSS2" rather than the whole school;
     * pass explicit fee_ids to remind a hand-picked set instead.
     */
    public function remindBulk(Request $request): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'finance.manage')) {
            return $denied;
        }

        $school = $this->schoolFromRequest($request);

        $validator = Validator::make($request->all(), [
            'fee_ids'          => 'nullable|array|min:1',
            'fee_ids.*'        => 'integer|exists:fees,id',
            'class_id'         => 'nullable|exists:classes,id',
            'academic_year_id' => 'nullable|exists:academic_years,id',
            'term_id'          => 'nullable|exists:terms,id',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'messages' => $validator->errors()], 422);
        }

        $query = Fee::with('student.guardians')
            ->where('school_id', $school?->id ?? 0)
            ->where('balance', '>', 0)
            ->whereNotIn('status', ['paid', 'cancelled']);

        if ($request->filled('fee_ids')) {
            $query->whereIn('id', $request->fee_ids);
        } else {
            if ($request->filled('class_id')) {
                $query->where('class_id', $request->class_id);
            }
            if ($request->filled('academic_year_id')) {
                $query->where('academic_year_id', $request->academic_year_id);
            }
            if ($request->filled('term_id')) {
                $query->where('term_id', $request->term_id);
            }
        }

        $fees = $query->get();

        $feesReminded = 0;
        $emailsSent = 0;
        foreach ($fees as $fee) {
            $sent = $this->sendFeeReminder($fee);
            if ($sent > 0) {
                $feesReminded++;
                $emailsSent += $sent;
            }
        }

        return response()->json([
            'message' => "Reminded {$feesReminded} of {$fees->count()} outstanding fee(s), {$emailsSent} email(s) sent.",
            'fees_matched' => $fees->count(),
            'fees_reminded' => $feesReminded,
            'emails_sent' => $emailsSent,
        ]);
    }

    /**
     * Dispatch the reminder email(s) for one fee and stamp last_reminded_at.
     * Returns the number of recipients emailed (0 means nobody had an
     * address on file — caller decides how to report that).
     */
    private function sendFeeReminder(Fee $fee): int
    {
        $student = $fee->student;
        $recipients = collect();

        if ($student) {
            foreach ($student->guardians as $guardian) {
                if (! empty($guardian->email)) {
                    $recipients->push($guardian->email);
                }
            }
            if ($recipients->isEmpty() && ! empty($student->email)) {
                $recipients->push($student->email);
            }
        }
        $recipients = $recipients->unique()->values();

        if ($recipients->isEmpty()) {
            return 0;
        }

        $studentName = $student?->full_name ?? 'your child';
        $balance = number_format((float) $fee->balance, 2);
        $dueDate = optional($fee->due_date)->format('d M Y') ?? 'N/A';

        $bankAccounts = SchoolBankAccount::where('school_id', $fee->school_id)
            ->orderByDesc('is_primary')
            ->get();

        $paymentInfo = $bankAccounts->isEmpty()
            ? ''
            : "\n\nPlease make payment to:\n" . $bankAccounts->map(fn ($a) => sprintf(
                "%s\n  Bank: %s\n  Account Name: %s\n  Account Number: %s",
                $a->is_primary ? '(Primary)' : '',
                $a->bank_name,
                $a->account_name,
                $a->account_number
            ))->implode("\n\n");

        $subject = "Fee Payment Reminder — {$fee->fee_type}";
        $body = "Dear Parent/Guardian,\n\n"
            . "This is a reminder that {$studentName}'s {$fee->fee_type} fee has an outstanding balance of "
            . "₦{$balance}, due {$dueDate}.{$paymentInfo}\n\n"
            . "If you have already made this payment, please disregard this message.\n\n"
            . "Thank you.";

        foreach ($recipients as $email) {
            SendEmailJob::dispatch($email, $subject, $body, [], [], (string) $fee->school_id, false, 'fee_reminder');
        }

        $fee->update(['last_reminded_at' => now()]);

        return $recipients->count();
    }

    /**
     * Resolve the acting school the same way the rest of this controller
     * does: an explicit school_id, falling back to the tenant's only school.
     */
    private function schoolFromRequest(Request $request): ?School
    {
        return School::find($request->school_id) ?? School::first();
    }

    /**
     * POST /financial/fees/{fee}/adjust {kind: discount|credit, amount?, percent?, reason}
     * Takes a discount or credit off a bill: added as a "Less:" line, so the invoice shows
     * the subtotal, the discount / credit and the new total; the balance follows.
     */
    public function adjust(Request $request, $feeId): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'finance.manage')) {
            return $denied;
        }
        $v = $request->validate([
            'kind' => 'required|in:discount,credit',
            'amount' => 'nullable|numeric|min:0.01',
            'percent' => 'nullable|numeric|min:0.01|max:100',
            'reason' => 'nullable|string|max:120',
        ]);
        $fee = Fee::with('items')->find($feeId);
        if (! $fee) {
            return response()->json(['error' => 'Fee not found'], 404);
        }
        if (empty($v['amount']) && empty($v['percent'])) {
            return response()->json(['message' => 'Enter an amount or a percentage.'], 422);
        }
        DB::transaction(function () use ($fee, $v) {
            // A fee without a breakdown gets one line for what it was, so the discount shows under it.
            if ($fee->items->isEmpty()) {
                FeeItem::create(['fee_id' => $fee->id, 'name' => ucwords(str_replace('_', ' ', (string) $fee->fee_type)) ?: 'School fees', 'amount' => (float) $fee->amount]);
            }
            $billed = (float) FeeItem::where('fee_id', $fee->id)->where('amount', '>', 0)->sum('amount');
            $off = ! empty($v['percent']) ? round($billed * (float) $v['percent'] / 100, 2) : round((float) $v['amount'], 2);
            $current = (float) FeeItem::where('fee_id', $fee->id)->sum('amount');
            $off = min($off, max($current, 0));
            $name = ($v['kind'] === 'credit' ? 'Credit' : 'Discount')
                . (! empty($v['percent']) ? ' (' . rtrim(rtrim(number_format((float) $v['percent'], 2), '0'), '.') . '%)' : '')
                . (! empty($v['reason']) ? ' — ' . trim($v['reason']) : '');
            FeeItem::create(['fee_id' => $fee->id, 'name' => $name, 'amount' => -$off]);
            $fee->amount = round((float) FeeItem::where('fee_id', $fee->id)->sum('amount'), 2);
            $fee->is_customized = true;
            $fee->save();   // balance and status follow (Fee::booted)
            \App\Support\AuditLog::record('fee', $fee->id, $v['kind'], "{$name}: ₦" . number_format($off, 2) . " off fee #{$fee->id}");
        });
        if (\App\Support\FeeInvoices::ready()) {
            \App\Support\FeeInvoices::sync((int) $fee->id);
        }

        return response()->json(['message' => ucfirst($v['kind']) . ' applied', 'fee' => $fee->fresh('items')]);
    }

    /** DELETE /financial/fees/{fee}/adjust/{item} — take a discount / credit line off again. */
    public function removeAdjustment(Request $request, $feeId, $itemId): JsonResponse
    {
        if ($denied = $this->requireCapability($request, 'finance.manage')) {
            return $denied;
        }
        $item = FeeItem::where('fee_id', $feeId)->where('id', $itemId)->where('amount', '<', 0)->first();
        if (! $item) {
            return response()->json(['error' => 'Discount / credit not found'], 404);
        }
        $fee = Fee::find($feeId);
        $item->delete();
        $fee->amount = round((float) FeeItem::where('fee_id', $feeId)->sum('amount'), 2);
        $fee->save();
        if (\App\Support\FeeInvoices::ready()) {
            \App\Support\FeeInvoices::sync((int) $feeId);
        }

        return response()->json(['message' => 'Removed', 'fee' => $fee->fresh('items')]);
    }
}
