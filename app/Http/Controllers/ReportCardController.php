<?php

namespace App\Http\Controllers;

use App\Models\SchoolSignature;
use App\Models\StudentResult;
use App\Models\PsychomotorAssessment;
use App\Models\School;
use App\Models\Student;
use App\Support\PsychomotorConfig;
use App\Support\ResultReportBuilder;
use App\Services\HtmlToPdfService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

class ReportCardController extends Controller
{
    /**
     * Get report card data (JSON format)
     */
    public function getReportCard(Request $request, $studentId, $termId, $academicYearId): JsonResponse
    {
        try {
            $bundle = $this->loadResultBundle($request, (int) $studentId, (int) $termId, (int) $academicYearId);
            if ($bundle instanceof JsonResponse) {
                return $bundle;
            }

            ['result' => $result, 'psychomotor' => $psychomotor, 'config' => $config, 'payload' => $payload] = $bundle;
            $psychReport = PsychomotorConfig::formatForReport($psychomotor, $config);
            $commentsOnly = $config?->isCommentsOnly() ?? false;

            $subjects = collect($payload['subjects'] ?? [])->map(function ($row) use ($config) {
                $mapped = [
                    'subject' => $row['subject']['name'] ?? $row['subject'] ?? 'N/A',
                    'total_score' => $row['total_score'] ?? null,
                    'grade' => $row['grade'] ?? null,
                    'remark' => $row['remark'] ?? null,
                ];

                if ($config?->show_ca_breakdown ?? true) {
                    $mapped['ca_total'] = $row['ca_score'] ?? null;
                    $mapped['exam_score'] = $row['exam_score'] ?? null;
                }

                if ($config?->show_subject_position ?? false) {
                    $mapped['position'] = $row['position'] ?? null;
                }

                return $mapped;
            });

            $extras = \App\Support\ReportCardExtras::settings($config);
            $commentFields = $extras['comment_boxes'];
            $resolved = \App\Support\ReportCardExtras::comments($result, $psychReport, $extras, (float) $result->average_score);

            $comments = [];
            foreach ($commentFields as $field) {
                $key = $field['key'] ?? null;
                if (! $key) {
                    continue;
                }
                $comments[$key] = [
                    'label' => $field['label'] ?? $key,
                    'text'  => $resolved[$key] ?? null,
                ];
            }

            $reportCard = [
                'student' => $payload['student'],
                'academic' => [
                    'class' => $result->class->name ?? 'N/A',
                    'term' => $result->term->name ?? 'N/A',
                    'academic_year' => $result->academicYear->year ?? 'N/A',
                    'result_type' => $result->result_type ?? 'end_term',
                ],
                'summary' => [
                    'total_score' => $commentsOnly ? null : round((float) $result->total_score, 2),
                    'average_score' => $commentsOnly ? null : round((float) $result->average_score, 2),
                    'grade' => $result->grade,
                    'position' => ($config && ! $config->show_position) ? null : $result->position,
                    'out_of' => $result->out_of,
                    'class_average' => ($config && ! $config->show_class_average) ? null : round((float) ($result->class_average ?? 0), 2),
                    'comments_only' => $commentsOnly,
                ],
                'subjects' => $commentsOnly ? [] : $subjects,
                'psychomotor' => $psychReport,
                'comments' => $comments,
                'next_term_begins' => ($config && $config->show_next_term_date)
                    ? ResultReportBuilder::resolveNextTermBegins($result)
                    : null,
                'status' => $result->status,
                'configuration' => $config ? [
                    'show_psychomotor' => $config->show_psychomotor,
                    'show_affective' => $config->show_affective,
                    'show_next_term_date' => $config->show_next_term_date,
                    'grade_style' => $config->grade_style,
                ] : null,
            ];

            $school = $result->student?->class?->school ?? School::first();
            $reportCard['school'] = [
                'name'    => $school?->name,
                'logo'    => $school?->logo,
                'address' => $school?->address,
                'phone'   => $school?->phone,
                'email'   => $school?->email,
            ];
            $reportCard['signatures'] = $school
                ? SchoolSignature::resolveForReportCard($school->id, $this->resolveClassTeacherId($result->student))
                    ->map(function ($s) {
                        $arr = $s->toArray();
                        $arr['signature_url'] = $s->signature_url;
                        return $arr;
                    })
                : collect();

            return response()->json(['report_card' => $reportCard, 'data' => $payload]);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Failed to fetch report card',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Return a print-ready HTML page for the report card.
     * Opens in the browser — user triggers Ctrl+P / Print to PDF.
     */
    public function generatePDF(Request $request, $studentId, $termId, $academicYearId): Response
    {
        $bundle = $this->loadResultBundle($request, (int) $studentId, (int) $termId, (int) $academicYearId);
        if ($bundle instanceof JsonResponse) {
            return response('<h2>Result not found</h2>', 404)->header('Content-Type', 'text/html');
        }

        ['result' => $result, 'psychomotor' => $psychomotor, 'config' => $config, 'attendance' => $attendance, 'classSize' => $classSize] = $bundle;

        if ($result->status !== 'published') {
            $user = Auth::user();
            $ownId = $this->ownStudentId($user);
            if ($ownId !== null) {
                return response('<h2>Result not yet published</h2><p>Your school will publish results when ready.</p>', 403)
                    ->header('Content-Type', 'text/html; charset=utf-8');
            }
            $guardianStudentIds = $this->accessibleStudentIdsForGuardian($user);
            if ($guardianStudentIds !== null && in_array((int) $studentId, $guardianStudentIds, true)) {
                return response('<h2>Result not yet published</h2>', 403)
                    ->header('Content-Type', 'text/html; charset=utf-8');
            }
        }

        $psychReport   = PsychomotorConfig::formatForReport($psychomotor, $config, true);
        $commentsOnly  = $config?->isCommentsOnly() ?? false;
        $school        = $result->student?->class?->school ?? School::first();
        $signatures    = $school
            ? SchoolSignature::resolveForReportCard($school->id, $this->resolveClassTeacherId($result->student))
            : collect();
        $schoolLogo    = $this->resolveAssetUrl($school?->logo);
        $schoolName    = e($school?->name ?? 'School');
        $addressLine = trim(implode('  |  ', array_filter([$school?->address, $school?->phone, $school?->email])));
        $schoolAddress = e($addressLine);
        $studentName   = e($result->student?->user?->name ?? 'N/A');
        $admissionNumber = e($result->student?->admission_number ?? '');
        $gender        = e(ucfirst($result->student?->gender ?? ''));
        $photoUrl      = $this->resolveAssetUrl($result->student?->profile_picture ?: $result->student?->user?->profile_picture);
        $className     = e($result->class?->name ?? 'N/A');
        $termName      = e($result->term?->name ?? 'N/A');
        $academicYear  = e($result->academicYear?->name ?? $result->academicYear?->year ?? '');
        $passMark      = (float) ($config?->gradingSystem?->pass_mark ?? 50);
        $extras        = \App\Support\ReportCardExtras::settings($config);
        // Class with its arm ("YEAR ONE GOLD") and the number of pupils: in the pupil's arm (No. in Arm)
        // or the whole class (No. in Class), or not printed — the school's choice (it showed 72 for
        // the whole of a class split into arms).
        $armId = (int) ($result->student?->arm_id ?? 0);
        $armName = $armId ? (string) \Illuminate\Support\Facades\DB::table('arms')->where('id', $armId)->value('name') : '';
        if (! empty($extras['show_arm']) && $armName !== '' && stripos($className, e($armName)) === false) {
            $className .= ' ' . e($armName);
        }
        $sizeByArm = $armId && ($extras['class_size_by'] ?? 'arm') === 'arm';
        $classSize = $sizeByArm
            ? \App\Models\Student::where('class_id', $result->class_id)->where('arm_id', $armId)->count()
            : $classSize;
        $classSizeLabel = $sizeByArm ? 'No. in Arm' : 'No. in Class';

        // "Remarks only" set-ups (nursery) grade with their own remark bands.
        $remarkBands = ($config?->grade_style === 'remarks_only')
            ? collect((array) ($config->remark_bands ?? []))->filter(fn ($b) => trim((string) ($b['remark'] ?? '')) !== '')
                ->map(fn ($b) => ['remark' => trim((string) $b['remark']), 'min' => (float) ($b['min'] ?? 0), 'max' => (float) ($b['max'] ?? 100)])
                ->sortByDesc('min')->values()->all()
            : [];
        [$height, $weight] = \App\Support\ReportCardExtras::vitals((int) $studentId, (int) $termId, (int) $academicYearId);
        // The stamp is uploaded like a signature (role "school_stamp") but printed on its own.
        // A plain collection: Eloquent's except() matches model ids and re-indexes, losing the role keys.
        $signatures = $signatures->toBase();
        $stamp = $signatures['school_stamp'] ?? null;
        $signatures = $signatures->except(['school_stamp']);

        // Mid-term report: the mid-term CA(s) and a percentage — no exam, cumulative or promotion.
        $isMid = ($result->result_type ?? 'end_term') === 'mid_term';
        // The school chooses what the half-term report shows (Result Settings → Report card).
        $showPosition = (bool) ($config?->show_position ?? true);
        $showSubjectPosition = (bool) ($config?->show_subject_position ?? false);
        if ($isMid) {
            $half = array_merge(\App\Support\ReportCardExtras::HALF_TERM_DEFAULTS, (array) ($extras['half_term'] ?? []));
            $showPosition = $showPosition && ! empty($half['show_position']);
            $showSubjectPosition = $showSubjectPosition && ! empty($half['show_position']);
            foreach (['show_class_stats', 'show_psychomotor', 'show_attendance', 'show_grade_legend', 'show_vitals', 'show_term_dates'] as $k) {
                $extras[$k] = ! empty($extras[$k]) && ! empty($half[$k]);
            }
            if (empty($half['show_comments'])) {
                $extras['comment_boxes'] = [];
            }
        }
        $midCaMax = collect();
        $midCaLabel = 'CA';
        if ($isMid && ! $commentsOnly) {
            $midCas = \Illuminate\Support\Facades\DB::table('continuous_assessments')
                ->where('class_id', $result->class_id)->where('term_id', $result->term_id)
                ->when(\Illuminate\Support\Facades\Schema::hasColumn('continuous_assessments', 'counts_for_mid_term'), fn ($q) => $q->where('counts_for_mid_term', true))
                ->get(['subject_id', 'name', 'total_marks']);
            $midCaMax = $midCas->groupBy('subject_id')->map(fn ($g) => (float) $g->sum('total_marks'));
            $names = $midCas->pluck('name')->unique()->values();
            $midCaLabel = $names->count() === 1 ? (string) $names->first() : 'CA';
        }

        // Marks possible per subject for the CA and exam columns (full-term report).
        $caMaxBySubject = collect();
        $examMaxBySubject = collect();
        if (! $isMid && ! $commentsOnly) {
            $caMaxBySubject = \Illuminate\Support\Facades\DB::table('continuous_assessments')
                ->where('class_id', $result->class_id)->where('term_id', $result->term_id)
                ->groupBy('subject_id')->pluck(\Illuminate\Support\Facades\DB::raw('SUM(total_marks)'), 'subject_id')->map(fn ($v) => (float) $v);
            $examMaxBySubject = \Illuminate\Support\Facades\DB::table('exams')
                ->where('class_id', $result->class_id)->where('term_id', $result->term_id)->where('academic_year_id', $result->academic_year_id)
                ->tap(fn ($q) => \App\Support\ExamScope::counted($q))->where(fn ($q) => $q->whereNull('type')->orWhereIn('type', ['exam', 'test']))
                ->groupBy('subject_id')->pluck(\Illuminate\Support\Facades\DB::raw('SUM(total_marks)'), 'subject_id')->map(fn ($v) => (float) $v);
        }
        // Subjects graded without scores have no marks possible.
        $subjectIdsOnResult = $result->subjectResults->reject(fn ($sr) => (bool) ($sr->subject?->grade_only ?? false))->pluck('subject_id');
        // The marks possible go in the column heading only (the school's set-up, the same for every
        // subject); where subjects still differ, the heading shows the most common one.
        $uniform = function ($maxes) use ($subjectIdsOnResult) {
            $vals = $subjectIdsOnResult->map(fn ($id) => $maxes[$id] ?? null)->filter(fn ($v) => $v !== null)->values();
            return $vals->isEmpty() ? null : $vals->countBy(fn ($v) => (string) $v)->sortDesc()->keys()->map(fn ($k) => (float) $k)->first();
        };
        $caHeadMax = $uniform($caMaxBySubject);
        $examHeadMax = $uniform($examMaxBySubject);
        // On the set-up's scale (CA 40 + Exam 60) the exam column is out of the exam weight, whatever
        // papers are set so far (a CBT of 20 with the theory paper to come showed "Exam (20)").
        if ($config && (float) $config->ca_weight > 0 && (float) $config->exam_weight > 0
            && abs((float) $config->ca_weight + (float) $config->exam_weight - 100) < 0.01) {
            $examHeadMax = (float) $config->exam_weight;
        }
        $midHeadMax = $isMid ? $uniform($midCaMax) : null;
        $withMax = fn ($v, $max, $headMax) => self::num($v);

        // Each CA in its own column, as in Result Settings (1st CA 20 · 2nd CA 20 · Exam 60), with
        // "—" where nothing was entered — not one combined CA figure.
        $caLists = collect();
        $myCa = collect();
        $caHeads = [];
        // "CA and exam" (Result settings → Columns, or a set-up with a single CA): one CA column with
        // the CA total, then the exam — not each test in its own column.
        $caCombined = ($config?->custom_settings['ca_columns'] ?? null) === 'combined'
            || count(array_filter((array) ($config?->assessment_components ?: []), fn ($c) => ! empty($c['name'] ?? null))) === 1;
        if ($caCombined && $config && (float) $config->ca_weight > 0 && abs((float) $config->ca_weight + (float) $config->exam_weight - 100) < 0.01) {
            $caHeadMax = (float) $config->ca_weight;
        }
        if (! $isMid && ! $commentsOnly && ! $caCombined) {
            $caLists = \Illuminate\Support\Facades\DB::table('continuous_assessments')
                ->where('class_id', $result->class_id)->where('term_id', $result->term_id)
                ->orderBy('assessment_date')->orderBy('id')->get(['id', 'subject_id', 'name', 'total_marks'])->groupBy('subject_id');
            $myCa = \Illuminate\Support\Facades\DB::table('ca_scores')->where('student_id', $result->student_id)
                ->whereIn('continuous_assessment_id', $caLists->flatten(1)->pluck('id'))->pluck('score', 'continuous_assessment_id');
            $nCa = (int) $subjectIdsOnResult->map(fn ($id) => count($caLists[$id] ?? []))->max();
            $components = array_values((array) ($config?->assessment_components ?: []));
            for ($i = 0; $i < $nCa; $i++) {
                $label = $components[$i]['name'] ?? null;
                $max = $components[$i]['max'] ?? null;
                if (! $label) {
                    $names = $subjectIdsOnResult->map(fn ($id) => ($caLists[$id] ?? collect())->values()[$i]->name ?? null)->filter()->countBy()->sortDesc();
                    $label = (string) ($names->keys()->first() ?? 'CA ' . ($i + 1));
                }
                if ($max === null) {
                    $max = $uniform($subjectIdsOnResult->mapWithKeys(fn ($id) => [$id => isset(($caLists[$id] ?? collect())->values()[$i]) ? (float) ($caLists[$id]->values()[$i]->total_marks) : null])->filter(fn ($v) => $v !== null)->all());
                }
                $caHeads[] = ['label' => $label, 'max' => $max];
            }
        }
        $caCells = function ($sr, string $failCls) use ($caLists, $myCa, $caHeads, $examMaxBySubject): string {
            $cells = '';
            $list = ($caLists[$sr->subject_id] ?? collect())->values();
            foreach (array_keys($caHeads) as $i) {
                $ca = $list[$i] ?? null;
                $v = $ca ? ($myCa[$ca->id] ?? null) : null;
                $cells .= '<td' . $failCls . '>' . ($v === null ? '—' : self::num($v)) . '</td>';
            }
            $hasExam = isset($examMaxBySubject[$sr->subject_id]);

            return $cells . '<td' . $failCls . '>' . ($hasExam ? self::num($sr->exam_score) : '—') . '</td>';
        };

        // Last term of the session: earlier terms' totals and the annual average go in the same table.
        $cum = (! $isMid && ! $commentsOnly && ($extras['show_cumulative'] || $extras['show_promotion']))
            ? \App\Support\ReportCardExtras::cumulative($result, $extras, $passMark) : null;
        $cumCols = ($cum && $extras['show_cumulative'] && $cum['rows']) ? array_slice($cum['term_names'], 0, -1) : [];
        $cumBySubject = $cum ? collect($cum['rows'])->keyBy('subject') : collect();

        // Class figures: the school picks average / lowest / highest separately (Report card options).
        $statAvg = $extras['show_class_stats'] && $extras['show_class_average'];
        $statLow = $extras['show_class_stats'] && $extras['show_class_low'];
        $statHigh = $extras['show_class_stats'] && $extras['show_class_high'];

        $subjectRows = '';
        $gradedRows = '';
        if (! $commentsOnly) {
            foreach ($result->subjectResults as $sr) {
                // Graded without scores: in their own small table under the scores, so they don't
                // look like zeros in the CA / exam columns.
                $gOnly   = (bool) ($sr->subject?->grade_only ?? false);
                if ($gOnly) {
                    $gradedRows .= '<tr class="graded-row"><td>' . e($sr->subject?->name ?? 'N/A') . '</td><td colspan="@SPAN@"><strong>' . e($sr->grade ?? '') . '</strong></td></tr>';
                    continue;
                }
                $isFail  = ! $gOnly && (float) $sr->total_score < $passMark;
                $failCls = $isFail ? ' class="fail-cell"' : '';
                $subj    = e($sr->subject?->name ?? 'N/A');
                $caCol   = ($config?->show_ca_breakdown ?? true)
                    ? ($caHeads ? $caCells($sr, $failCls) : "<td{$failCls}>" . $withMax($sr->ca_total, null, $caHeadMax) . "</td><td{$failCls}>" . $withMax($sr->exam_score, null, $examHeadMax) . '</td>')
                    : '';
                $total = self::num($sr->total_score);
                $prevCols = '';
                $annualCol = '';
                if ($cumCols) {
                    $c = $cumBySubject[$sr->subject?->name ?? ''] ?? null;
                    foreach (array_keys($cumCols) as $ti) {
                        $v = $c['terms'][$ti] ?? null;
                        $prevCols .= '<td>' . ($v === null ? '—' : self::num($v)) . '</td>';
                    }
                    $avg = $c['average'] ?? null;
                    $annualCol = '<td' . ($avg !== null && $avg < $passMark ? ' class="fail-cell"' : '') . '><strong>' . ($avg === null ? '—' : self::num($avg)) . '</strong></td>';
                }
                $grade = e($sr->grade ?? '');
                $pos   = $showSubjectPosition ? '<td>' . e((string) ($sr->position ?? '')) . '</td>' : '';
                $classStatsCol = $sr->class_average !== null
                    ? ($statAvg ? '<td>' . self::num($sr->class_average) . '</td>' : '')
                        . ($statLow ? '<td>' . e((string) ($sr->lowest_score ?? '')) . '</td>' : '')
                        . ($statHigh ? '<td>' . e((string) ($sr->highest_score ?? '')) . '</td>' : '')
                    : '';
                $rmk = e($sr->teacher_remark ?? '');
                if ($gOnly) {
                    $dash = '<td>—</td>';
                    $caCol = $caCol !== '' ? $dash . $dash : '';
                    $total = '—';
                    $prevCols = str_repeat($dash, count($cumCols));
                    $annualCol = $cumCols ? $dash : '';
                    $pos = $showSubjectPosition ? '<td></td>' : '';
                    $classStatsCol = $sr->class_average !== null ? str_repeat('<td></td>', (int) $statAvg + (int) $statLow + (int) $statHigh) : '';
                }
                if ($isMid) {
                    $max = $midCaMax[$sr->subject_id] ?? null;
                    $caCell = $gOnly ? '—' : $withMax($sr->ca_total, $max, $midHeadMax);
                    $pct = $gOnly ? '—' : "{$total}%";
                    $subjectRows .= "<tr><td>{$subj}</td><td{$failCls}>{$caCell}</td><td{$failCls}><strong>{$pct}</strong></td><td{$failCls}>{$grade}</td>{$pos}{$classStatsCol}<td>{$rmk}</td></tr>";
                    continue;
                }
                $subjectRows .= "<tr><td>{$subj}</td>{$caCol}{$prevCols}<td{$failCls}><strong>{$total}</strong></td>{$annualCol}<td{$failCls}>{$grade}</td>{$pos}{$classStatsCol}<td>{$rmk}</td></tr>";
            }
        }
        $hasClassStats = ! $commentsOnly && ($statAvg || $statLow || $statHigh) && $result->subjectResults->contains(fn ($sr) => $sr->class_average !== null);

        $psychHtml = '';
        if ($psychReport && (! empty($psychReport['skills']) || ! empty($psychReport['affective']))) {
            $psychHtml = '<div class="skills-grid">';
            foreach (array_merge($psychReport['skills'] ?? [], $psychReport['affective'] ?? []) as $item) {
                $meaning = \App\Support\ReportCardExtras::ratingMeaning($extras, $item['rating'] ?? null);
                $psychHtml .= '<div class="skill-row"><span>' . e($item['label']) . '</span><strong>' . e((string) ($item['rating'] ?? '—'))
                    . ($meaning ? ' <em class="rating-word">' . e($meaning) . '</em>' : '') . '</strong></div>';
            }
            $keyBits = [];
            $ratingKey = $extras['rating_key'];
            krsort($ratingKey);
            foreach ($ratingKey as $n => $word) {
                $keyBits[] = '<b>' . e((string) $n) . '</b> ' . e($word);
            }
            $psychHtml .= '</div><div class="rating-key">Key: ' . implode(' &nbsp;·&nbsp; ', $keyBits) . '</div>';
        }

        // Signatures: the class teacher's and the head's sit beside their own comments (the stamp with
        // the head's); any other line the school adds (director, proprietor…) goes in the row below.
        $classTeacherId = $this->resolveClassTeacherId($result->student);
        $aliases = ['principal' => ['principal', 'head_teacher', 'headteacher', 'head_of_school'], 'class_teacher' => ['class_teacher', 'form_teacher']];
        $slots = collect((array) $extras['signature_slots'])->filter(fn ($sl) => ! empty($sl['role']))->keyBy('role');
        $sigFor = function (string $role, ?string $label = null) use ($signatures, $aliases, $classTeacherId, $slots) {
            $sig = null;
            foreach ($aliases[$role] ?? [$role] as $r) {
                if (isset($signatures[$r])) {
                    $sig = $signatures[$r];
                    break;
                }
            }
            $name = $sig?->name ?: match ($role) {
                'class_teacher' => $classTeacherId ? \App\Models\Teacher::with('user')->find($classTeacherId)?->user?->name : null,
                'principal' => \App\Models\User::whereIn('role', ['principal'])->value('name'),
                default => \App\Models\User::where('role', $role)->value('name'),
            };
            $label = $label ?? ($slots[$role]['label'] ?? ucwords(str_replace('_', ' ', $role)));
            $img = $sig?->signature_url ? '<img src="' . $sig->signature_url . '" class="sig-img" alt="">' : '<div class="sig-line"></div>';

            return '<div class="sig-block">' . $img . '<div class="sig-name">' . e((string) $name) . '</div><div class="sig-role">' . e((string) $label) . '</div></div>';
        };
        $commentSigners = ['class_teacher_comment' => 'class_teacher', 'principal_comment' => 'principal'];
        $signedBeside = [];
        foreach ($extras['comment_boxes'] as $field) {
            if (isset($commentSigners[$field['key'] ?? ''])) {
                $signedBeside[] = $commentSigners[$field['key']];
            }
        }
        $sigHtml = '';
        foreach ($slots as $role => $slot) {
            if (! in_array($role, $signedBeside, true)) {
                $sigHtml .= $sigFor((string) $role);
            }
        }
        if (! empty($extras['show_parent_signature'])) {
            $sigHtml .= '<div class="sig-block"><div class="sig-line"></div><div class="sig-name">&nbsp;</div><div class="sig-role">Parent / Guardian</div></div>';
        }

        // Marks possible for the whole result: half-term = the half-term CAs' marks; otherwise 100 a subject.
        $totalPossible = $isMid
            ? $subjectIdsOnResult->sum(fn ($id) => (float) ($midCaMax[$id] ?? 0))
            : $subjectIdsOnResult->count() * 100;
        // Total mark from the marks in the table (half-term: the CA marks; full term: each subject's
        // total), so it always matches what is printed, even on results made before a change.
        $scored = $result->subjectResults->reject(fn ($sr) => (bool) ($sr->subject?->grade_only ?? false));
        $totalMark = round((float) ($isMid ? $scored->sum(fn ($sr) => (float) $sr->ca_total) : $scored->sum(fn ($sr) => (float) $sr->total_score)), 2);
        $overallFail = $commentsOnly ? false : (float) $result->total_score < $passMark && $result->grade;
        $summaryHtml = '';
        if (! $commentsOnly) {
            $summaryHtml = '<div class="overall-summary">'
                . (! empty($extras['show_class_size']) ? "<div><span class=\"lbl\">{$classSizeLabel}</span><span class=\"val\">{$classSize}</span></div>" : '')
                // As schools print it: subjects offered, total mark, mark obtainable and % of mark.
                . '<div><span class="lbl">Subjects Offered</span><span class="val">' . $subjectIdsOnResult->count() . '</span></div>'
                . '<div><span class="lbl">Total Mark</span><span class="val">' . self::num($totalMark) . '</span></div>'
                . ($totalPossible ? '<div><span class="lbl">Mark Obtainable</span><span class="val">' . self::num($totalPossible) . '</span></div>' : '')
                . '<div><span class="lbl">% of Mark</span><span class="val">' . self::num($totalPossible ? $totalMark / $totalPossible * 100 : (float) $result->average_score) . '%</span></div>'
                . '<div><span class="lbl">Grade</span><span class="val' . ($overallFail ? ' fail-text' : '') . '">' . e($result->grade ?? '') . '</span></div>';
            if ($showPosition) {
                $outOf = $result->out_of ? " / {$result->out_of}" : '';
                $summaryHtml .= '<div><span class="lbl">Position</span><span class="val">' . e((string) ($result->position ?? '')) . $outOf . '</span></div>';
            }
            if ($config?->show_class_average ?? true) {
                $summaryHtml .= '<div><span class="lbl">Class Avg</span><span class="val">' . self::num(($result->class_average ?? 0)) . '%</span></div>';
            }
            $summaryHtml .= '</div>';
            if ($extras['show_summary']) {
                $summaryHtml .= '<div class="grade-summary">';
                if ($remarkBands) {
                    // Remarks only (e.g. nursery): how many subjects got each remark, not Distinction / Credit / Fail.
                    $counts = $result->subjectResults->filter(fn ($sr) => (string) $sr->grade !== '')->countBy(fn ($sr) => (string) $sr->grade);
                    $summaryHtml .= '<span>Subjects offered: <strong>' . $result->subjectResults->count() . '</strong></span>';
                    foreach ($remarkBands as $b) {
                        if ($n = (int) ($counts[$b['remark']] ?? 0)) {
                            $summaryHtml .= '<span>' . e($b['remark']) . ': <strong>' . $n . '</strong></span>';
                        }
                    }
                } else {
                    $sum = \App\Support\ReportCardExtras::summary($result, $config?->gradingSystem?->grade_boundaries ?? [], $passMark);
                    $summaryHtml .= '<span>Subjects offered: <strong>' . $sum['subjects'] . '</strong></span>';
                    foreach ($sum['bands'] as $band => $count) {
                        $summaryHtml .= '<span>' . e($band) . ': <strong>' . $count . '</strong></span>';
                    }
                }
                $summaryHtml .= '</div>';
            }
        }

        $reportTitle = $isMid ? 'Half-Term Report' : 'Student Report Card';
        $tableHeader = '';
        if (! $commentsOnly) {
            $classStatsHead = $hasClassStats ? ($statAvg ? '<th>Class Avg</th>' : '') . ($statLow ? '<th>Class Low</th>' : '') . ($statHigh ? '<th>Class High</th>' : '') : '';
            $tableHeader = $isMid
                ? '<table class="perf"><thead><tr><th>Subject</th><th>' . e($midCaLabel) . ($midHeadMax !== null ? ' (' . self::num($midHeadMax) . ')' : '') . '</th><th>Percentage</th><th>Grade</th>'
                    . ($showSubjectPosition ? '<th>Position</th>' : '') . $classStatsHead
                    . '<th>Remark</th></tr></thead><tbody>' . $subjectRows . '</tbody></table>'
                : '<table class="perf"><thead><tr><th>Subject</th>'
                . (($config?->show_ca_breakdown ?? true)
                    ? ($caHeads
                        ? implode('', array_map(fn ($h) => '<th>' . e($h['label']) . ($h['max'] !== null ? ' (' . self::num($h['max']) . ')' : '') . '</th>', $caHeads))
                        : '<th>CA' . ($caHeadMax !== null ? ' (' . self::num($caHeadMax) . ')' : '') . '</th>')
                      . '<th>Exam' . (($config?->exam_weight ?? $examHeadMax) ? ' (' . self::num($examHeadMax ?? $config->exam_weight) . ')' : '') . '</th>'
                    : '')
                . implode('', array_map(fn ($t) => '<th>' . e($t) . '</th>', $cumCols))
                . ($cumCols ? '<th>' . e($result->term?->name ?? 'This term') . '</th><th>' . ($cum['is_last'] ? 'Annual Avg' : 'Cumulative Avg') . '</th>' : '<th>Total (100)</th>')
                . '<th>Grade</th>'
                . ($showSubjectPosition ? '<th>Position</th>' : '')
                . $classStatsHead
                . '<th>Remark</th></tr></thead><tbody>' . $subjectRows . '</tbody></table>';
        }

        $gradeLegendHtml = '';
        $boundaries = $config?->gradingSystem?->grade_boundaries ?? [];
        if ($remarkBands) {
            // Remarks only: the key is the set-up's remarks (Excellent 80–100 …), not the letter scale.
            $gradeLegendHtml = $extras['show_grade_legend'] ? '<div class="grade-legend">' . implode('', array_map(fn ($b) => '<div><strong>' . e($b['remark']) . '</strong> '
                . (int) $b['min'] . '&ndash;' . (int) $b['max'] . '</div>', $remarkBands)) . '</div>' : '';
            $boundaries = [];
        }
        if (! empty($boundaries) && $extras['show_grade_legend']) {
            $gradeLegendHtml = '<div class="grade-legend">';
            foreach ($boundaries as $b) {
                $gradeLegendHtml .= '<div><strong>' . e((string) ($b['grade'] ?? '')) . '</strong> ' . (int) ($b['min'] ?? 0) . '&ndash;' . (int) ($b['max'] ?? 0) . ' (' . e($b['remark'] ?? '') . ')</div>';
            }
            $gradeLegendHtml .= '</div>';
        }

        // No stamp uploaded: leave a ring to stamp by hand.
        $stampHtml = ! $extras['show_stamp'] ? '' : ($stamp?->signature_url
            ? '<div class="sig-block stamp"><img src="' . $stamp->signature_url . '" alt="School stamp"><div class="sig-role">School Stamp</div></div>'
            : '<div class="sig-block stamp"><div class="stamp-ring">STAMP</div><div class="sig-role">School Stamp</div></div>');
        $resolvedComments = \App\Support\ReportCardExtras::comments($result, $psychReport, $extras, (float) $result->average_score);
        $commentHtml = '';
        foreach ($extras['comment_boxes'] as $field) {
            $key = (string) ($field['key'] ?? '');
            $label = e($field['label'] ?? $key);
            $known = in_array($key, ['class_teacher_comment', 'principal_comment'], true);
            $text  = $known ? e((string) ($resolvedComments[$key] ?? ($result->{$key} ?? ''))) : '';
            $signer = $commentSigners[$key] ?? null;
            $beside = $signer ? $sigFor($signer) . ($signer === 'principal' ? $stampHtml : '') : '';
            $commentHtml .= '<table class="cmt"><tr><td class="cmt-text"><div class="comment-label">' . $label . '</div><div class="comment-box' . ($text === '' ? ' blank' : '') . '">' . $text . '</div></td>'
                . ($beside ? '<td class="cmt-sig">' . $beside . '</td>' : '') . '</tr></table>';
        }

        $signaturesRow = ($sigHtml || ! in_array('principal', $signedBeside, true))
            ? '<div class="signatures">' . $sigHtml . (in_array('principal', $signedBeside, true) ? '' : $stampHtml) . '</div>' : '';

        // The child's portfolio pictures for the term (Preschool Progress Report → Portfolio), on their own page.
        $portfolioHtml = '';
        if (\Illuminate\Support\Facades\Schema::hasTable('student_portfolio_items')) {
            $pics = \Illuminate\Support\Facades\DB::table('student_portfolio_items')->where('student_id', $result->student_id)
                ->where('academic_year_id', $result->academic_year_id)->where('term_id', $result->term_id)
                ->orderBy('sort_order')->orderBy('id')->get();
            if ($pics->isNotEmpty()) {
                $cells = $pics->map(fn ($p) => '<div class="pf-cell"><img src="' . e((string) $this->resolveAssetUrl($p->image_url)) . '" alt="">'
                    . ($p->caption ? '<div class="pf-cap">' . e($p->caption) . '</div>' : '') . '</div>')->implode('');
                $portfolioHtml = '<div class="pf-page"><div class="section-head">Portfolio</div><p class="pf-note">An overview of our term in pictures.</p><div class="pf-grid">' . $cells . '</div></div>';
            }
        }

        $nextTermHtml = '';
        $fmtDate = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('j F Y') : '';
        $dateBits = [];
        if ($isMid) {
            // Half-term report: the half-term dates, not the end of term.
            if ($extras['show_term_dates'] && $result->term?->half_term_starts) {
                $dateBits[] = 'Half-Term Break Begins: <strong>' . e($fmtDate($result->term->half_term_starts)) . '</strong>';
            }
            if ($extras['show_term_dates'] && $result->term?->half_term_resumes) {
                $dateBits[] = 'School Resumes: <strong>' . e($fmtDate($result->term->half_term_resumes)) . '</strong>';
            }
        } elseif ($extras['show_term_dates'] && $result->term?->end_date) {
            $dateBits[] = 'This Term Ends: <strong>' . e($fmtDate($result->term->end_date)) . '</strong>';
        }
        if (! $isMid && (($config?->show_next_term_date ?? true) || $extras['show_term_dates'])) {
            $nextTerm = ResultReportBuilder::resolveNextTermBegins($result);
            if ($nextTerm) {
                $dateBits[] = 'Next Term Begins: <strong>' . e($fmtDate($nextTerm)) . '</strong>';
            }
        }
        // Shown at the top, in the Attendance panel (not at the bottom of the page).
        $termDatesPanel = $dateBits ? '<table class="kv term-dates">' . implode('', array_map(
            fn ($b) => '<tr><td>' . preg_replace('/:\s*<strong>.*$/s', '', $b) . '</td><td>' . (preg_match('/<strong>(.*?)<\/strong>/s', $b, $mm) ? $mm[1] : '') . '</td></tr>', $dateBits)) . '</table>' : '';

        // Last term: annual average, subjects failed and the promotion decision under the summary.
        $cumulativeHtml = '';
        if ($cum) {
            $promo = $extras['show_promotion'] && $cum['promotion']
                ? '<div><span class="lbl">Promotion</span><span class="val promo-' . e(\Illuminate\Support\Str::slug($cum['promotion'])) . '">' . e($cum['promotion']) . '</span></div>' : '';
            $cumulativeHtml = '<div class="overall-summary annual"><div><span class="lbl">' . ($cum['is_last'] ? 'Annual Average' : 'Cumulative Average') . '</span><span class="val">' . ($cum['annual_average'] === null ? '—' : number_format($cum['annual_average'], 1) . '%') . '</span></div>'
                . '<div><span class="lbl">Subjects Failed (' . ($cum['is_last'] ? 'annual' : 'so far') . ')</span><span class="val">' . $cum['failed'] . '</span></div>' . $promo . '</div>';
        }


        // Larger, easier-to-read text (default on).
        // Fit on one page: tighter spacing, three-column skills, same readable sizes (on by default).
        $remarksGap = $extras['fit_one_page'] ? '6px' : '18px';
        $fitCss = $extras['fit_one_page'] ? 'body{font-size:12.5px;line-height:1.22;padding:8px 12px} table.header{margin-bottom:6px} table.header td{padding:0 0 5px} .header img{max-height:60px;max-width:60px} .header-text h1{font-size:24px} .header-text p.addr{font-size:12px} .header-text p.report-title{font-size:12px;margin-top:1px} table.two-col{margin-bottom:6px} .panel-head,.section-head{font-size:11px;padding:3px 8px} .panel-body{padding:4px 8px} .kv tr td:first-child{font-size:11.5px;padding:1px 0} .kv tr td:last-child{font-size:12.5px;padding:1px 0} .photo-wrap img,.photo-fallback{width:78px;height:90px} table.pb td.photo-cell{width:88px;padding-right:8px} .section-head{margin:6px 0 0} table.perf th{font-size:10.5px;padding:3px 5px} table.perf td{font-size:12px;padding:2px 5px;line-height:1.15} .overall-summary{margin-bottom:4px} .overall-summary>div{padding:2px 4px} .overall-summary .lbl{font-size:9px;margin-bottom:0} .overall-summary .val{font-size:14px} .grade-summary{margin:3px 0 4px;padding:3px 8px;font-size:11px} .grade-legend{padding:3px 8px;font-size:9.5px;margin-bottom:4px} .grade-legend>div{margin-right:8px} .skills-grid{padding:2px 8px} .skills-grid>.skill-row{width:31.5%;margin-right:1.8%} .skill-row{font-size:11px;padding:1px 0} .rating-key{font-size:9.5px;padding:1px 8px 0} .comments-wrap{padding:4px 8px} table.cmt{margin-bottom:3px} .comment-label{font-size:10.5px;margin-bottom:1px} .comment-box{font-size:12px;padding:3px 8px} table.cmt td.cmt-sig .sig-block{min-width:110px} .sig-img{max-height:36px} table.cmt td.cmt-sig .stamp img{max-height:56px} table.cmt td.cmt-sig .stamp-ring,.stamp-ring{width:52px;height:52px;line-height:52px} .sig-name{font-size:11px} .sig-role{font-size:9.5px} .next-term{font-size:11px;margin:3px 0} .footer{margin-top:3px}' : '';
        $largeCss = $extras['large_text'] ? 'body{font-size:14px;line-height:1.35} .header-text h1{font-size:27px} .header-text p.addr{font-size:14px} .header-text p.report-title{font-size:14px}'
            . ' .kv tr td:first-child{font-size:13px} .kv tr td:last-child{font-size:14px} .panel-head,.section-head{font-size:13px;padding:6px 10px}'
            . ' table.perf th{font-size:12px;padding:6px 7px} table.perf td{font-size:13.5px;padding:5px 7px} table.perf td:last-child{white-space:nowrap} .overall-summary .lbl{font-size:11px} .overall-summary .val{font-size:17px}'
            . ' .grade-legend{font-size:12px} .skill-row{font-size:13px} .comment-label{font-size:12px} .comment-box{font-size:13.5px;padding:7px 10px} .next-term{font-size:13px}'
            . ' .sig-name{font-size:13px} .sig-role{font-size:11.5px} .attendance-table td{font-size:20px} .rating-key{font-size:11.5px} .grade-summary{font-size:12.5px}' : '';
        $watermarkHtml = ($extras['show_watermark'] && $schoolLogo) ? '<img class="watermark" src="' . $schoolLogo . '" alt="">' : '';

        $logoHtml = $schoolLogo
            ? "<img src=\"{$schoolLogo}\" alt=\"{$schoolName} logo\">"
            : '<div class="logo-fallback">' . mb_strtoupper(mb_substr($schoolName, 0, 1)) . '</div>';

        $photoHtml = $photoUrl
            ? "<img src=\"{$photoUrl}\" alt=\"{$studentName}\">"
            : '<div class="photo-fallback"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><circle cx="12" cy="8" r="4"/><path d="M4 20c0-4 3.5-7 8-7s8 3 8 7"/></svg></div>';

        $attendanceHtml = ($attendance['opened'] ?? 0) > 0
            ? '<div class="panel-head">Attendance</div><table class="attendance-table"><thead><tr><th>School Days</th><th>Present</th><th>Absent</th></tr></thead>'
              . '<tbody><tr><td>' . (int) $attendance['opened'] . '</td><td class="present">' . (int) $attendance['present'] . '</td><td class="absent">' . (int) $attendance['absent'] . '</td></tr></tbody></table>'
            : '<div class="panel-head">Attendance</div><p class="muted">Not recorded for this term.</p>';
        // Attendance panel only when attendance was taken (an empty "not recorded" box wastes space).
        $hasAttendance = $extras['show_attendance'] && ($attendance['opened'] ?? 0) > 0;
        $panelInside = ($hasAttendance ? $attendanceHtml : '') . ($termDatesPanel ? '<div class="panel-head">Term dates</div><div class="panel-body">' . $termDatesPanel . '</div>' : '');
        $attendanceCol = $panelInside !== '' ? '</td><td class="gap"></td><td><div class="panel">' . $panelInside . '</div>' : '';
        $soloClass = $attendanceCol === '' ? ' solo' : '';

        $dob = $result->student?->date_of_birth;
        $infoRows = '<tr><td>Name</td><td>' . $studentName . '</td></tr>'
            . ($extras['show_admission_no'] ? '<tr><td>Admission No.</td><td>' . $admissionNumber . '</td></tr>' : '')
            . ($extras['show_gender'] ? '<tr><td>Gender</td><td>' . $gender . '</td></tr>' : '')
            . ($extras['show_dob'] ? '<tr><td>Date of Birth</td><td>' . ($dob ? e($dob->format('j M Y')) : '—') . '</td></tr>' : '')
            . ($extras['show_age'] ? '<tr><td>Age</td><td>' . ($dob ? (int) $dob->age . ' years' : '—') . '</td></tr>' : '')
            . ($extras['show_class'] ? '<tr><td>Class</td><td>' . $className . '</td></tr>' : '')
            . ($extras['show_session'] ? '<tr><td>Session</td><td>' . $academicYear . '</td></tr>' : '');
        $photoCell = $extras['show_photo'] ? '<td class="photo-cell"><div class="photo-wrap">' . $photoHtml . '</div></td>' : '';

        $vitalsRows = '';
        if ($extras['show_vitals'] && ($height || $weight)) {
            $vitalsRows = '<tr><td>Height / Weight</td><td>' . ($height ? e(self::num($height)) . ' cm' : '—') . ' &nbsp;/&nbsp; ' . ($weight ? e(self::num($weight)) . ' kg' : '—') . '</td></tr>';
        }

        $tableHeaderSectionHead = $commentsOnly ? '' : '<div class="section-head">Academic Performance</div>';
        // Subjects graded without scores: under the scored subjects in the same table, the grade
        // spread across the score columns (so they don't look like zeros).
        $gradedTable = '';
        if ($gradedRows !== '') {
            if ($tableHeader !== '' && str_contains($tableHeader, '</tbody></table>')) {
                $span = max(1, preg_match_all('/<th[\s>]/', $tableHeader) - 1);
                $tableHeader = preg_replace('/<\/tbody><\/table>/', str_replace('@SPAN@', (string) $span, $gradedRows) . '</tbody></table>', $tableHeader, 1);
            } else {
                $gradedTable = '<table class="perf graded"><thead><tr><th>Subject</th><th>Grade</th></tr></thead><tbody>' . str_replace('@SPAN@', '1', $gradedRows) . '</tbody></table>';
            }
        }
        $psychSectionHtml = ($psychHtml !== '' && $extras['show_psychomotor'])
            ? '<div class="section-head">Skills Development &amp; Behavioural Attributes</div>' . $psychHtml
            : '';

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Report Card – {$studentName}</title>
<style>
  * { box-sizing: border-box; margin: 0; padding: 0; }
  html, body { height: 100%; }
  body { font-family: 'Segoe UI', Arial, sans-serif; font-size: 12.5px; color: #1a1a1a; padding: 14px 18px; line-height: 1.25; }
  table.header { width: 100%; border-collapse: collapse; border-bottom: 3px solid #1a3a6b; margin-bottom: 10px; }
  table.header td { vertical-align: middle; padding: 0 0 8px; }
  table.header td.h-logo { width: 84px; }
  table.header td.h-badge { width: 130px; text-align: right; }
  .header img { max-height: 72px; max-width: 72px; object-fit: contain; }
  .logo-fallback { width: 52px; height: 52px; border-radius: 50%; background: #1a3a6b; color: #fff; display: flex; align-items: center; justify-content: center; font-size: 22px; font-weight: bold; }
  .header-text { padding: 0 10px; }
  .header-text h1 { font-size: 23px; color: #1a3a6b; letter-spacing: 0.2px; }
  .header-text p.addr { font-size: 12.5px; color: #555; margin-top: 1px; }
  .header-text p.report-title { font-size: 12.5px; color: #1a3a6b; font-weight: 600; margin-top: 3px; }
  .badge { text-align: center; border: 2px solid #1a3a6b; border-radius: 6px; width: 120px; }
  .badge div { padding: 3px 8px; font-weight: bold; font-size: 10.5px; }
  .badge .b-class { background: #fff; color: #1a3a6b; }
  .badge .b-term { background: #1a3a6b; color: #fff; font-size: 9px; }

  table.two-col { width: 100%; border-collapse: separate; border-spacing: 0; margin-bottom: 10px; }
  table.two-col > tbody > tr > td { width: 50%; vertical-align: top; padding: 0; }
  table.two-col td.gap { width: 10px; }
  table.two-col.solo > tbody > tr > td { width: 100%; }
  .panel { border: 1px solid #d5deec; border-radius: 6px; overflow: hidden; }
  .panel-head { background: #eef2fb; color: #1a3a6b; font-weight: 700; font-size: 9.5px; padding: 4px 10px; text-transform: uppercase; letter-spacing: 0.3px; }
  .panel-body { padding: 7px 10px; }
  table.pb { width: 100%; border-collapse: collapse; }
  table.pb td { vertical-align: top; padding: 0; }
  table.pb td.photo-cell { width: 108px; padding-right: 12px; }
  .kv { width: 100%; }
  .kv tr td:first-child { color: #556; font-size: 11.5px; padding: 2px 0; width: 42%; }
  .kv tr td:last-child { font-weight: 600; font-size: 12.5px; padding: 2px 0; }
  .photo-wrap img, .photo-fallback { width: 96px; height: 112px; border-radius: 6px; object-fit: cover; border: 1px solid #d5deec; flex-shrink: 0; }
  .photo-fallback { display: flex; align-items: center; justify-content: center; background: #eef2fb; color: #9aabc9; }
  .photo-fallback svg { width: 44px; height: 44px; }
  .attendance-table { width: 100%; }
  .attendance-table th { background: #f7f9fd; color: #667; font-size: 9px; padding: 4px; text-transform: uppercase; }
  .attendance-table td { text-align: center; font-size: 15px; font-weight: 700; padding: 5px 8px; color: #1a3a6b; }
  .attendance-table td.absent { color: #c0392b; }
  .muted { padding: 7px 10px; color: #999; font-size: 10px; }

  .section-head { background: #1a3a6b; color: #fff; font-weight: 700; font-size: 10.5px; padding: 4px 10px; margin: 10px 0 0; text-transform: uppercase; letter-spacing: 0.3px; border-radius: 5px 5px 0 0; }
  table.perf { width: 100%; border-collapse: collapse; border: 1px solid #d5deec; border-top: none; margin-bottom: 2px; }
  table.perf th { background: #f7f9fd; color: #1a3a6b; padding: 4px 6px; text-align: left; font-size: 9px; text-transform: uppercase; border-bottom: 2px solid #d5deec; }
  table.perf td { padding: 3px 6px; border-bottom: 1px solid #eef2fb; font-size: 10px; }
  table.perf tr:nth-child(even) td { background: #fafcff; }
  table.perf td.fail-cell { color: #c0392b; font-weight: 700; }
  .pf-page { page-break-before: always; break-before: page; padding-top: 6px; }
  .pf-note { font-size: 11px; color: #666; margin: 4px 0 8px; }
  .pf-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; }
  .pf-cell img { width: 100%; aspect-ratio: 1 / 1; object-fit: cover; border: 1px solid #ccc; border-radius: 4px; }
  .pf-cap { font-size: 10px; text-align: center; margin-top: 2px; }
  table.perf.graded { margin-top: 4px; }
  table.perf tr.graded-row td[colspan] { text-align: left; padding-left: 10px; }
  table.perf .of { color: #888; font-size: 0.85em; font-weight: 400; }

  .overall-summary { display: table; width: 100%; table-layout: fixed; border: 1px solid #d5deec; border-top: none; border-radius: 0 0 6px 6px; margin-bottom: 8px; }
  .overall-summary > div { display: table-cell; text-align: center; padding: 5px 4px; border-right: 1px solid #eef2fb; }
  .overall-summary > div:last-child { border-right: none; }
  .overall-summary .lbl { display: block; font-size: 8px; color: #778; text-transform: uppercase; margin-bottom: 2px; }
  .overall-summary .val { display: block; font-size: 13px; font-weight: 700; color: #1a3a6b; }
  .overall-summary .val.fail-text { color: #c0392b; }

  .grade-legend > div { display: inline-block; margin-right: 12px; }
  .grade-legend { display: block; background: #f7f9fd; border: 1px solid #d5deec; border-radius: 5px; padding: 5px 10px; font-size: 9px; color: #445; margin-bottom: 10px; }

  .skills-grid > .skill-row { display: inline-block; width: 47%; margin-right: 3%; vertical-align: top; }
  .skills-grid { display: block; border: 1px solid #d5deec; border-top: none; padding: 5px 10px; border-radius: 0 0 6px 6px; }
  .skill-row { padding: 2px 0; border-bottom: 1px dotted #e3e8f2; font-size: 10px; }
  .skill-row strong { float: right; }
  .rating-key { font-size: 9px; color: #667; padding: 3px 10px 0; }
  .skill-row span { color: #445; }
  .skill-row strong { color: #1a3a6b; }

  .comments-wrap { border: 1px solid #d5deec; border-top: none; padding: 8px 10px; border-radius: 0 0 6px 6px; }
  .comment-block { margin-bottom: 6px; }
  .comment-block:last-child { margin-bottom: 0; }
  .comment-label { font-size: 9px; font-weight: 700; color: #1a3a6b; text-transform: uppercase; margin-bottom: 2px; }
  .comment-box { background: #fafcff; border: 1px dashed #b9c6de; padding: 4px 8px; border-radius: 4px; font-size: 10px; min-height: 12px; font-style: italic; color: #333; }

  .next-term { font-size: 10px; color: #555; margin: 8px 0; text-align: right; }
  .signatures { margin-top: 12px; padding-top: 8px; border-top: 1px solid #d5deec; }
  .sig-block { display: inline-block; vertical-align: bottom; text-align: center; min-width: 130px; margin-right: 24px; }
  .sig-line { border-bottom: 1px solid #333; width: 130px; height: 30px; }
  .sig-img { max-height: 46px; max-width: 140px; }
  table.cmt { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
  table.cmt td { vertical-align: bottom; padding: 0; }
  table.cmt td.cmt-sig { width: 1%; white-space: nowrap; padding-left: 12px; text-align: center; }
  table.cmt td.cmt-sig .sig-block { margin-right: 6px; min-width: 120px; }
  table.cmt td.cmt-sig .stamp img { max-height: 70px; }
  table.cmt td.cmt-sig .stamp-ring { width: 64px; height: 64px; line-height: 64px; }
  .sig-name { font-size: 10px; font-weight: 600; margin-top: 2px; }
  .sig-role { font-size: 9px; color: #778; }
  .footer { text-align: center; margin-top: 8px; font-size: 8px; color: #aab; }

  .watermark { position: fixed; top: 50%; left: 50%; width: 62%; max-width: 460px; transform: translate(-50%, -50%); opacity: 0.07; z-index: -1; }
  table.perf td, table.perf th { border: 1.6px solid #5b6f99; }
  table.perf { border: 2px solid #1a3a6b; }
  .skills-grid, .comments-wrap, .overall-summary, .grade-summary { border-width: 1.6px; border-color: #5b6f99; }
  .skill-row { border-bottom: 1px solid #b9c6de; }
  table.perf tr:nth-child(even) td { background: transparent; }
  .grade-summary span { display: inline-block; margin-right: 18px; }
  .grade-summary { display: block; border: 1px solid #d5deec; border-radius: 5px; padding: 6px 10px; margin: 6px 0 10px; font-size: 10.5px; }
  .grade-summary strong { color: #1a3a6b; }
  .stamp-ring { width: 78px; height: 78px; border: 2px dashed #b9c6de; border-radius: 50%; margin: 0 auto 2px; line-height: 78px; text-align: center; font-size: 9px; color: #b9c6de; letter-spacing: 2px; }
  .comment-box.blank { min-height: 30px; }
  .rating-word { font-weight: 400; font-style: normal; font-size: 0.85em; color: #555; }
  .stamp img { max-height: 90px; max-width: 120px; opacity: 0.85; transform: rotate(-8deg); }
  .promo-promoted { color: #15803d !important; }
  .promo-promoted-on-trial { color: #b45309 !important; }
  .promo-repeat-class { color: #c0392b !important; }
  {$largeCss}
  {$fitCss}
  @media print { body { padding: 0 8px; } @page { size: A4; margin: 0.9cm; } }
</style>
</head>
<body>
{$watermarkHtml}
<table class="header"><tr>
  <td class="h-logo">{$logoHtml}</td>
  <td class="header-text">
    <h1>{$schoolName}</h1>
    <p class="addr">{$schoolAddress}</p>
    <p class="report-title">{$reportTitle} &nbsp;&middot;&nbsp; {$academicYear}</p>
  </td>
  <td class="h-badge"><div class="badge">
    <div class="b-class">{$className}</div>
    <div class="b-term">{$termName}</div>
  </div></td>
</tr></table>

<table class="two-col{$soloClass}"><tr><td>
  <div class="panel">
    <div class="panel-head">Student's Personal Data</div>
    <div class="panel-body"><table class="pb"><tr>{$photoCell}<td>
      <table class="kv">
        {$infoRows}
        {$vitalsRows}
      </table>
    </td></tr></table>
    </div>
  </div>
  {$attendanceCol}
</td></tr></table>

{$tableHeaderSectionHead}
{$tableHeader}
{$gradedTable}
{$summaryHtml}
{$cumulativeHtml}
{$gradeLegendHtml}
{$psychSectionHtml}
<div class="section-head" style="margin-top:{$remarksGap};">Remarks &amp; Conclusion</div>
<div class="comments-wrap">{$commentHtml}</div>
{$nextTermHtml}
{$signaturesRow}
{$portfolioHtml}
<div class="footer">Generated by Compasse</div>
<script>window.onload = function() { window.print(); }</script>
</body>
</html>
HTML;

        return $this->reportCardPdfResponse($request, $html, (int) $studentId);
    }

    private function reportCardPdfResponse(Request $request, string $html, int $studentId): Response
    {
        $html = \App\Support\SchoolColor::apply($html);
        if ($request->query('format') === 'html') {
            return response($html, 200)->header('Content-Type', 'text/html; charset=utf-8');
        }

        $html = (string) preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $html);

        try {
            $pdf = app(HtmlToPdfService::class)->fromHtml($html);
        } catch (\Throwable $e) {
            return response(
                '<h2>PDF generation failed</h2><p>'.e($e->getMessage()).'</p><p>Open the Print view instead.</p>',
                500
            )->header('Content-Type', 'text/html; charset=utf-8');
        }

        // Saved under the student's name, e.g. "Ada Okafor - 1st Term Report Card.pdf".
        $st = \App\Models\Student::withTrashed()->find($studentId);
        $who = trim(($st?->first_name ?? '') . ' ' . ($st?->last_name ?? '')) ?: "Student {$studentId}";
        $term = $request->route('termId') ? (\App\Models\Term::find($request->route('termId'))?->name ?? '') : '';
        $kind = $request->query('result_type') === 'mid_term' ? 'Half-Term Report' : 'Report Card';
        $filename = trim(preg_replace('/[\\\\\/:*?"<>|]+/', ' ', "{$who} - {$term} {$kind}")) . '.pdf';

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * @return array{result: StudentResult, psychomotor: ?PsychomotorAssessment, config: ?\App\Models\ResultConfiguration, payload: array}|JsonResponse
     */
    private function loadResultBundle(Request $request, int $studentId, int $termId, int $academicYearId): array|JsonResponse
    {
        $resultType = $request->query('result_type', 'end_term');

        // Draft results follow the current scores and Result Settings (they kept the figures of
        // whenever Generate was last pressed).
        $classOfResult = StudentResult::where('student_id', $studentId)->where('term_id', $termId)
            ->where('academic_year_id', $academicYearId)->where('result_type', $resultType)->value('class_id');
        if ($classOfResult) {
            \App\Support\ResultFreshness::ensure((int) $classOfResult, $termId, $academicYearId, (string) $resultType);
        }

        $result = StudentResult::where('student_id', $studentId)
            ->where('term_id', $termId)
            ->where('academic_year_id', $academicYearId)
            ->where('result_type', $resultType)
            ->with([
                'student.user',
                'student.class',
                'class',
                'term',
                'academicYear',
                'subjectResults.subject',
            ])
            ->first();

        if (! $result) {
            return response()->json([
                'error' => 'Result not found',
                'message' => 'No result available for this student and term',
            ], 404);
        }

        $denied = $this->authorizeStudentResultAccess((int) $studentId, $result);
        if ($denied) {
            return $denied;
        }

        $psychomotor = PsychomotorAssessment::where('student_id', $studentId)
            ->where('term_id', $termId)
            ->where('academic_year_id', $academicYearId)
            ->with('assessedBy')
            ->first();

        $school = School::first();
        $config = ResultReportBuilder::resolveConfigForClass(
            (int) $result->class_id,
            (int) ($school?->id ?? 0)
        );
        $config?->loadMissing('gradingSystem');

        $payload = ResultReportBuilder::buildStudentPayload($result, $psychomotor, $config);
        // Totals the class teacher entered for the term win; else the daily register.
        $attendance = \App\Http\Controllers\TermAttendanceSummaryController::forReportCard($studentId, $result->term);
        $classSize = \App\Models\Student::where('class_id', $result->class_id)->count();

        return compact('result', 'psychomotor', 'config', 'payload', 'attendance', 'classSize');
    }

    /**
     * Image fields (school logo, student photo) are stored either as a full
     * URL (S3 uploads) or a relative path on the local public disk, same
     * ambiguity SchoolSignature::signature_url already resolves — using the
     * raw column as an <img src> breaks for local-disk uploads.
     */
    /** 36 → "36", 36.5 → "36.5", 36.25 → "36.3" (no trailing .0 on report cards). */
    private static function num($v): string
    {
        $r = round((float) $v, 1);

        return $r == floor($r) ? number_format($r, 0) : number_format($r, 1);
    }

    private function resolveAssetUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }
        if (str_starts_with($path, 'http')) {
            return $path;
        }

        return \App\Support\TenantUrl::forPublicDiskKey($path);
    }

    /**
     * Students/guardians may only view published results; staff scoped by class when applicable.
     */
    private function authorizeStudentResultAccess(int $studentId, StudentResult $result): ?JsonResponse
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $ownId = $this->ownStudentId($user);
        if ($ownId !== null && (int) $ownId !== $studentId) {
            return $this->forbiddenResponse('You may only view your own results.');
        }

        $guardianStudentIds = null;
        if ($ownId === null) {
            $guardianStudentIds = $this->accessibleStudentIdsForGuardian($user);
            if ($guardianStudentIds !== null) {
                if (! in_array($studentId, $guardianStudentIds, true)) {
                    return $this->forbiddenResponse('This student is not one of your children.');
                }
            } else {
                $classIds = $this->accessibleClassIds($user);
                if ($classIds !== null) {
                    $studentClassId = Student::where('id', $studentId)->value('class_id');
                    if (! in_array((int) $studentClassId, $classIds, true)) {
                        return $this->forbiddenResponse('You are not assigned to this student\'s class.');
                    }
                }
            }
        }

        $isStudentOrGuardian = $ownId !== null || $guardianStudentIds !== null;
        if ($isStudentOrGuardian && $result->status !== 'published') {
            return response()->json([
                'error' => 'Result not found',
                'message' => 'Results for this term have not been published yet.',
            ], 404);
        }

        return null;
    }

    /**
     * Bulk download report cards for class
     */
    public function bulkDownload(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'class_id' => 'required|exists:classes,id',
            'term_id' => 'required|exists:terms,id',
            'academic_year_id' => 'required|exists:academic_years,id',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors()
            ], 422);
        }

        try {
            $results = StudentResult::where('class_id', $request->class_id)
                ->where('term_id', $request->term_id)
                ->where('academic_year_id', $request->academic_year_id)
                ->where('status', 'published')
                ->with('student.user')
                ->get();

            if ($results->isEmpty()) {
                return response()->json([
                    'error' => 'No published results found for this class and term'
                ], 404);
            }

            $reportCards = $results->map(function($result) use ($request) {
                return [
                    'student_id' => $result->student_id,
                    'student_name' => $result->student->user->name ?? 'N/A',
                    'admission_number' => $result->student->admission_number,
                    'download_url' => route('report-cards.pdf', [
                        'studentId' => $result->student_id,
                        'termId' => $request->term_id,
                        'academicYearId' => $request->academic_year_id,
                    ]),
                ];
            });

            return response()->json([
                'message' => 'Report cards ready for download',
                'total' => $results->count(),
                'report_cards' => $reportCards
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Failed to prepare bulk download',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Email report card to parent/guardian
     */
    public function emailReportCard(Request $request, $studentId, $termId, $academicYearId): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'Validation failed',
                'messages' => $validator->errors()
            ], 422);
        }

        try {
            $result = StudentResult::where('student_id', $studentId)
                ->where('term_id', $termId)
                ->where('academic_year_id', $academicYearId)
                ->where('status', 'published')
                ->first();

            if (!$result) {
                return response()->json([
                    'error' => 'No published result found'
                ], 404);
            }

            // TODO: Implement email sending with PDF attachment
            // Mail::to($request->email)->send(new ReportCardMail($result));

            return response()->json([
                'message' => 'Email sending coming soon',
                'note' => 'Implement email service for report card delivery',
                'email' => $request->email
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Failed to email report card',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get printable report card (HTML format)
     */
    /**
     * GET /assessments/report-cards/class/{classId}/print?term_id&academic_year_id&result_type&arm_id?
     * Every pupil's report card for the class in one document, a page each — print it or save it as PDF.
     */
    public function classPrint(Request $request, int $classId): Response
    {
        $termId = (int) $request->query('term_id');
        $yearId = (int) $request->query('academic_year_id');
        $type = $request->query('result_type') === 'mid_term' ? 'mid_term' : 'end_term';
        if (! $termId || ! $yearId) {
            return response('<h2>Choose the term and session.</h2>', 422)->header('Content-Type', 'text/html');
        }
        $ids = StudentResult::where('student_results.class_id', $classId)->where('student_results.term_id', $termId)
            ->where('student_results.academic_year_id', $yearId)->where('student_results.result_type', $type)
            ->join('students', 'students.id', '=', 'student_results.student_id')->whereNull('students.deleted_at')
            ->when($request->filled('arm_id'), fn ($q) => $q->where('students.arm_id', (int) $request->query('arm_id')))
            ->orderBy('students.last_name')->orderBy('students.first_name')
            ->pluck('student_results.student_id');
        if ($ids->isEmpty()) {
            return response('<h2>No results for this class and term yet — generate them first.</h2>', 404)->header('Content-Type', 'text/html');
        }

        $head = '';
        $pages = [];
        foreach ($ids as $sid) {
            $sub = $request->duplicate(['result_type' => $type, 'format' => 'html']);
            $sub->setUserResolver($request->getUserResolver());
            $res = $this->generatePDF($sub, (int) $sid, $termId, $yearId);
            if ($res->getStatusCode() !== 200) {
                continue;
            }
            $html = (string) $res->getContent();
            if ($head === '' && preg_match('/<head[^>]*>(.*?)<\/head>/is', $html, $m)) {
                $head = $m[1];
            }
            if (preg_match('/<body[^>]*>(.*)<\/body>/is', $html, $m)) {
                $pages[] = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $m[1]);
            }
        }
        if (! $pages) {
            return response('<h2>None of these report cards could be opened.</h2>', 403)->header('Content-Type', 'text/html');
        }
        $className = e((string) \Illuminate\Support\Facades\DB::table('classes')->where('id', $classId)->value('name'));
        $head = preg_replace('/<title>.*?<\/title>/is', '', $head) . "<title>{$className} — report cards</title>"
            . '<style>.class-page{page-break-after:always;break-after:page;position:relative;isolation:isolate}.class-page:last-child{page-break-after:auto;break-after:auto}'
            // Each card keeps its own faint logo behind it: a fixed watermark would repeat on every page, one per card, and the
            // stack of them would print as a solid logo over the scores.
            . '.class-page .watermark{position:absolute;top:45%;left:50%;transform:translate(-50%,-50%);opacity:.07;z-index:-1;pointer-events:none}</style>';
        $body = implode('', array_map(fn ($p) => '<div class="class-page">' . $p . '</div>', $pages));

        return response("<!doctype html><html><head>{$head}</head><body>{$body}<script>window.addEventListener('load',()=>setTimeout(()=>window.print(),400))</script></body></html>", 200)
            ->header('Content-Type', 'text/html; charset=utf-8');
    }

    public function getPrintableReportCard(Request $request, $studentId, $termId, $academicYearId): Response
    {
        $request->merge(['format' => 'html']);

        return $this->generatePDF($request, $studentId, $termId, $academicYearId);
    }
}

