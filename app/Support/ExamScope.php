<?php

namespace App\Support;

use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Which exams count towards results: not cancelled ones, and not drafts — unless students
 * already sat or were scored on that draft (a CBT taken by the class and then put back to draft
 * still has its marks; they disappeared from results and report cards).
 */
class ExamScope
{
    public static function counted(QueryBuilder|EloquentBuilder $q, string $table = 'exams'): QueryBuilder|EloquentBuilder
    {
        return $q->where("{$table}.status", '!=', 'cancelled')
            ->where(fn ($w) => $w->where("{$table}.status", '!=', 'draft')
                ->orWhereExists(fn ($s) => $s->select(DB::raw(1))->from('exam_submissions')->whereColumn('exam_submissions.exam_id', "{$table}.id")));
    }
}
