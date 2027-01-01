<?php

namespace App\Support;

use Carbon\Carbon;

class ProfitLossMonthColumns
{
    public const COLUMNS_TOTAL = 'total';

    public const COLUMNS_MONTH = 'month';

    public const MAX_MONTHS = 12;

    public static function resolve(?string $columns): string
    {
        return $columns === self::COLUMNS_MONTH
            ? self::COLUMNS_MONTH
            : self::COLUMNS_TOTAL;
    }

    public static function isMonthly(?string $columns): bool
    {
        return self::resolve($columns) === self::COLUMNS_MONTH;
    }

    /**
     * Calendar months covering the period, clipped to the start and end dates.
     *
     * @return list<array{key: string, label: string, start_date: string, end_date: string}>
     */
    public static function forPeriod(string $startDate, string $endDate): array
    {
        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->startOfDay();

        if ($end->lt($start)) {
            [$start, $end] = [$end->copy(), $start->copy()];
        }

        $columns = [];
        $cursor = $start->copy()->startOfMonth();

        while ($cursor->lte($end)) {
            $monthStart = $cursor->copy()->startOfMonth();
            $monthEnd = $cursor->copy()->endOfMonth()->startOfDay();
            $columnStart = $monthStart->lt($start) ? $start->copy() : $monthStart;
            $columnEnd = $monthEnd->gt($end) ? $end->copy() : $monthEnd;

            $columns[] = [
                'key' => $cursor->format('Y-m'),
                'label' => $cursor->format('M Y'),
                'start_date' => $columnStart->toDateString(),
                'end_date' => $columnEnd->toDateString(),
            ];

            $cursor->addMonthNoOverflow()->startOfMonth();
        }

        return $columns;
    }

    /**
     * @param  list<array{key: string, label: string, start_date: string, end_date: string}>  $columns
     */
    public static function exceedsLimit(array $columns): bool
    {
        return count($columns) > self::MAX_MONTHS;
    }
}
