<?php

namespace App\Support;

use App\Models\Lease;
use Carbon\Carbon;
use Carbon\CarbonInterface;

class RentInvoiceWorkflowDates
{
    public const TIMEZONE = 'Australia/Melbourne';

    public const DEFAULT_ISSUE_DAY = 1;

    public const DEFAULT_DUE_DAY = 8;

    public const DEFAULT_SEND_DAY = 6;

    public static function day(CarbonInterface|string $value): Carbon
    {
        $date = $value instanceof CarbonInterface
            ? $value->toDateString()
            : Carbon::parse($value)->toDateString();

        return Carbon::parse($date, self::TIMEZONE)->startOfDay();
    }

    public static function clampDay(CarbonInterface $month, int $day): Carbon
    {
        $month = self::day($month)->startOfMonth();
        $day = max(1, min(31, $day));
        $lastDay = $month->copy()->endOfMonth()->day;

        return $month->copy()->day(min($day, $lastDay))->startOfDay();
    }

    /**
     * Issue, due, and send dates for one lease billing cycle.
     *
     * @return array{issue_date: Carbon, due_date: Carbon, send_date: Carbon, email_on: Carbon}
     */
    public static function forMonth(
        Lease $lease,
        int $issueDay,
        int $dueDay,
        int $sendDay,
        CarbonInterface $month,
    ): array {
        $month = self::day($month)->startOfMonth();
        $issueDate = self::clampDay($month, $issueDay);
        $start = self::day($lease->start_date);

        if ($start->gt($issueDate) && $start->isSameMonth($month)) {
            $issueDate = $start->copy();
        }

        $dueDate = self::clampDay($month, $dueDay);
        if ($dueDate->lt($issueDate)) {
            $dueDate = self::clampDay($month->copy()->addMonth(), $dueDay);
        }

        $sendDate = self::clampDay($month, $sendDay);
        if ($sendDate->gt($dueDate)) {
            $nextMonthSend = self::clampDay($month->copy()->addMonth(), $sendDay);
            if ($nextMonthSend->lte($dueDate)) {
                $sendDate = $nextMonthSend;
            }
        }

        $emailOn = $sendDate->lt($issueDate) ? $issueDate->copy() : $sendDate->copy();

        return [
            'issue_date' => $issueDate,
            'due_date' => $dueDate,
            'send_date' => $sendDate,
            'email_on' => $emailOn,
        ];
    }

    public static function sendFallsAfterDue(
        Lease $lease,
        int $issueDay,
        int $dueDay,
        int $sendDay,
        ?CarbonInterface $month = null,
    ): bool {
        $month = self::day($month ?? Carbon::now(self::TIMEZONE))->startOfMonth();

        foreach ([$month, $month->copy()->addMonthNoOverflow(), self::day('2026-02-01')] as $sample) {
            $dates = self::forMonth($lease, $issueDay, $dueDay, $sendDay, $sample);
            if ($dates['email_on']->gt($dates['due_date'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The cycle that is still open today, or the next cycle if the current one has passed its due date.
     *
     * @return array{month: Carbon, issue_date: Carbon, due_date: Carbon, send_date: Carbon, email_on: Carbon}
     */
    public static function upcomingCycle(
        Lease $lease,
        int $issueDay,
        int $dueDay,
        int $sendDay,
        ?CarbonInterface $today = null,
    ): array {
        $today = self::day($today ?? Carbon::now(self::TIMEZONE));
        $cursor = $today->copy()->startOfMonth()->subMonth();

        for ($i = 0; $i < 4; $i++) {
            $dates = self::forMonth($lease, $issueDay, $dueDay, $sendDay, $cursor);
            if ($today->lte($dates['due_date'])) {
                return array_merge(['month' => $cursor->copy()], $dates);
            }
            $cursor->addMonth();
        }

        $next = $today->copy()->startOfMonth()->addMonth();
        $dates = self::forMonth($lease, $issueDay, $dueDay, $sendDay, $next);

        return array_merge(['month' => $next], $dates);
    }

    /**
     * Cycles whose retry window includes today (issue date through due date).
     *
     * @return list<array{month: Carbon, issue_date: Carbon, due_date: Carbon, send_date: Carbon, email_on: Carbon}>
     */
    public static function openCycles(
        Lease $lease,
        int $issueDay,
        int $dueDay,
        int $sendDay,
        CarbonInterface $today,
    ): array {
        $today = self::day($today);
        $cycles = [];

        foreach ([$today->copy()->startOfMonth()->subMonth(), $today->copy()->startOfMonth()] as $month) {
            $dates = self::forMonth($lease, $issueDay, $dueDay, $sendDay, $month);
            if ($today->gte($dates['issue_date']) && $today->lte($dates['due_date'])) {
                $cycles[] = array_merge(['month' => $month->copy()], $dates);
            }
        }

        return $cycles;
    }
}
