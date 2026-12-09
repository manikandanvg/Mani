<?php

namespace App\Filament\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The search box of a table, made to find ANY detail of its rows (board 2026-12-09, the tables
 * under "Sales & Contracts"). Filament only searches the columns that are shown and declared
 * searchable — a column switched off in the column chooser, an amount, a date, a scheme name or
 * a user ID printed under the name was never found.
 *
 * Put on ONE always-visible column of the table:
 *
 *   ->searchable(query: fn (Builder $query, string $search) => WideSearch::apply($query, $search, [
 *       'member' => ['member_code', 'name', 'phone'],
 *       'plan'   => ['code', 'json:name'],
 *   ]))
 *
 * Every text, number and date column of the table itself is searched, plus the listed columns of
 * each relation ("json:" = a translatable JSON column). Filament calls it once per word typed,
 * so "LJW24796 P202" finds the rows that carry both.
 */
class WideSearch
{
    /** Own columns that are never worth a LIKE (long bodies, secrets). */
    protected const SKIP = ['content', 'otp', 'password', 'remember_token', 'lvlcom', 'attachments'];

    /**
     * @param  array<string, array<int, string>>  $relations  relation (dots allowed) => its columns
     * @param  array<int, string>  $skip  own columns to leave out
     */
    public static function apply(Builder $query, string $search, array $relations = [], array $skip = []): Builder
    {
        $search = trim($search);
        if ($search === '') {
            return $query;
        }
        $model = $query->getModel();

        return $query->where(function (Builder $w) use ($model, $search, $relations, $skip) {
            static::own($w, $model, $search, $skip);
            foreach ($relations as $relation => $columns) {
                $w->orWhereHas($relation, fn (Builder $r) => $r->where(function (Builder $x) use ($r, $columns, $search) {
                    foreach ($columns as $column) {
                        static::column($x, $r->getModel()->getTable(), $column, $search);
                    }
                }));
            }
        });
    }

    /** Every text / number / date column of the model's own table. */
    protected static function own(Builder $w, Model $model, string $search, array $skip): void
    {
        $table = $model->getTable();
        $number = static::number($search);
        $mysql = in_array($model->getConnection()->getDriverName(), ['mysql', 'mariadb'], true);
        $char = $mysql ? 'CHAR' : 'TEXT';
        foreach (IclTable::columnTypes($model) as $column => $type) {
            if (in_array($column, self::SKIP, true) || in_array($column, $skip, true)) {
                continue;
            }
            $col = $w->getQuery()->getGrammar()->wrap($table . '.' . $column);
            if (preg_match('/^(varchar|char|text|tinytext|mediumtext|enum)/', $type)) {
                $w->orWhere($table . '.' . $column, 'like', static::like($search));
            } elseif (preg_match('/^(decimal|double|float|numeric|int|bigint|smallint|mediumint)/', $type)) {
                // ids of other tables say nothing to the person searching
                if ($number !== null && ($column === 'id' || ! str_ends_with($column, '_id'))) {
                    $w->orWhereRaw('CAST(' . $col . ' AS ' . $char . ') LIKE ?', [static::like($number)]);
                }
            } elseif (preg_match('/^(date|datetime|timestamp)/', $type) && ! in_array($column, ['updated_at', 'deleted_at'], true)) {
                // 05-02-2024, 05/02/2024, 05 Feb 2024, February, 2024-02-05
                $w->orWhereRaw($mysql ? "DATE_FORMAT({$col}, '%d-%m-%Y %d/%m/%Y %d %b %Y %M %Y-%m-%d') LIKE ?" : "CAST({$col} AS TEXT) LIKE ?",
                    [static::like($search)]);
            }
        }
    }

    protected static function column(Builder $x, string $table, string $column, string $search): void
    {
        if (str_starts_with($column, 'json:')) {
            $col = $x->getQuery()->getGrammar()->wrap($table . '.' . substr($column, 5));
            $char = in_array($x->getModel()->getConnection()->getDriverName(), ['mysql', 'mariadb'], true) ? 'CHAR' : 'TEXT';
            $x->orWhereRaw('CAST(' . $col . ' AS ' . $char . ') LIKE ?', [static::like($search)]);

            return;
        }
        $x->orWhere($table . '.' . $column, 'like', static::like($search));
    }

    /** "1,50,000" / "₹48000.00" → "150000" / "48000.00"; null when the word is not a number. */
    protected static function number(string $search): ?string
    {
        $n = str_replace([',', '₹', ' '], '', $search);

        return $n !== '' && preg_match('/^\d+(\.\d*)?$/', $n) ? $n : null;
    }

    protected static function like(string $search): string
    {
        return '%' . addcslashes($search, '\\%_') . '%';
    }
}
