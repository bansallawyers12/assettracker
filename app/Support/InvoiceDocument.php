<?php

namespace App\Support;

use App\Models\BusinessEntity;
use App\Models\Invoice;
use App\Models\Lease;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

class InvoiceDocument
{
    public static function title(Invoice $invoice): string
    {
        if (self::chargesGst($invoice)) {
            return 'Tax invoice';
        }

        if ($invoice->lease_id) {
            return 'Rental invoice';
        }

        return 'Invoice';
    }

    public static function chargesGst(Invoice $invoice): bool
    {
        if ((float) $invoice->gst_amount > 0.005) {
            return true;
        }

        $lines = $invoice->relationLoaded('lines') ? $invoice->lines : $invoice->lines()->get();

        return $lines->contains(fn ($line): bool => (float) $line->gst_rate > 0);
    }

    public static function money(float|int|string|null $amount): string
    {
        $value = round((float) $amount, 2);
        $formatted = number_format(abs($value), 2);

        return ($value < 0 ? '-$' : '$').$formatted;
    }

    public static function contactPhone(BusinessEntity $businessEntity): ?string
    {
        if ($businessEntity->phoneNumberIsPlaceholder()) {
            return null;
        }

        $phone = trim((string) $businessEntity->phone_number);

        return $phone !== '' ? $phone : null;
    }

    public static function propertyLabel(Invoice $invoice): ?string
    {
        $asset = $invoice->asset;
        if ($asset === null) {
            return null;
        }

        $raw = trim((string) ($asset->address ?: $asset->name));
        if ($raw === '') {
            return null;
        }

        $formatted = AustralianAddress::formatForDisplay($raw);

        return $formatted !== '' ? $formatted : $raw;
    }

    public static function rentalPeriodLabel(Invoice $invoice): ?string
    {
        if (! $invoice->lease_id || $invoice->issue_date === null) {
            return null;
        }

        return self::rentalPeriodFor($invoice->issue_date, $invoice->lease);
    }

    public static function rentalPeriodFor(CarbonInterface $issueDate, ?Lease $lease = null): string
    {
        [$start, $end] = self::rentalPeriodBounds($issueDate, $lease);

        return $start->format('d/m/Y').' to '.$end->format('d/m/Y');
    }

    /**
     * @return array{0: CarbonInterface, 1: CarbonInterface}
     */
    public static function rentalPeriodBounds(CarbonInterface $issueDate, ?Lease $lease = null): array
    {
        $issue = Carbon::parse($issueDate)->startOfDay();
        $start = $issue->copy()->startOfMonth();
        $end = $issue->copy()->endOfMonth();

        if ($lease?->start_date && $lease->start_date->gt($start) && $lease->start_date->isSameMonth($issue)) {
            $start = $lease->start_date->copy()->startOfDay();
        }

        if ($lease?->end_date && $lease->end_date->lt($end) && $lease->end_date->isSameMonth($issue)) {
            $end = $lease->end_date->copy()->startOfDay();
        }

        return [$start, $end];
    }
}
