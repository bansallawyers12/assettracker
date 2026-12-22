<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\Lease;
use App\Models\Tenant;

class TenantLeaseSync
{
    /**
     * Create or update the tenant's lease from rent amount, frequency, move-in, and expiry.
     * GST and terms stay on the lease. A tenant with no rent amount or no move-in date is skipped.
     */
    public function sync(Asset $asset, Tenant $tenant): ?Lease
    {
        if (! $this->canSync($tenant)) {
            return null;
        }

        $attributes = $this->leaseAttributes($tenant);
        $lease = Lease::query()
            ->where('asset_id', $asset->id)
            ->where('tenant_id', $tenant->id)
            ->first();

        if ($lease) {
            $lease->update($attributes);

            return $lease->fresh();
        }

        return Lease::create([
            'asset_id' => $asset->id,
            'tenant_id' => $tenant->id,
            'rental_amount' => $attributes['rental_amount'],
            'payment_frequency' => $attributes['payment_frequency'],
            'start_date' => $attributes['start_date'],
            'end_date' => $attributes['end_date'],
            'gst_applicable' => $asset->defaultLeaseGstApplicable(),
            'terms' => $this->leaseTerms($tenant),
        ]);
    }

    /**
     * @return array{created: int, updated: int, skipped: int}
     */
    public function syncAsset(Asset $asset): array
    {
        $created = 0;
        $updated = 0;
        $skipped = 0;

        foreach ($asset->tenants as $tenant) {
            $existing = Lease::query()
                ->where('asset_id', $asset->id)
                ->where('tenant_id', $tenant->id)
                ->exists();

            $lease = $this->sync($asset, $tenant);
            if ($lease === null) {
                $skipped++;

                continue;
            }

            if ($existing) {
                $updated++;
            } else {
                $created++;
            }
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
        ];
    }

    /**
     * @return array{created: int, updated: int, skipped: int}
     */
    public function syncAll(): array
    {
        $totals = [
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
        ];

        Tenant::query()
            ->with('asset')
            ->orderBy('id')
            ->each(function (Tenant $tenant) use (&$totals): void {
                if ($tenant->asset === null) {
                    $totals['skipped']++;

                    return;
                }

                $existing = Lease::query()
                    ->where('asset_id', $tenant->asset_id)
                    ->where('tenant_id', $tenant->id)
                    ->exists();

                $lease = $this->sync($tenant->asset, $tenant);
                if ($lease === null) {
                    $totals['skipped']++;

                    return;
                }

                if ($existing) {
                    $totals['updated']++;
                } else {
                    $totals['created']++;
                }
            });

        return $totals;
    }

    public function canSync(Tenant $tenant): bool
    {
        return $tenant->move_in_date !== null
            && $tenant->rent_amount !== null
            && (float) $tenant->rent_amount > 0;
    }

    /**
     * @return array{rental_amount: mixed, payment_frequency: string, start_date: string, end_date: ?string}
     */
    private function leaseAttributes(Tenant $tenant): array
    {
        return [
            'rental_amount' => $tenant->rent_amount,
            'payment_frequency' => match ($tenant->rent_frequency ?? '') {
                'Weekly' => 'Weekly',
                'Monthly' => 'Monthly',
                default => 'Monthly',
            },
            'start_date' => $tenant->move_in_date->format('Y-m-d'),
            'end_date' => $tenant->lease_expiry_date?->format('Y-m-d'),
        ];
    }

    private function leaseTerms(Tenant $tenant): string
    {
        $parts = [];

        if ($tenant->lease_duration_value && $tenant->lease_duration_unit) {
            $parts[] = "Duration: {$tenant->lease_duration_value} {$tenant->lease_duration_unit}";
        }
        if ($tenant->lease_expiry_date) {
            $parts[] = 'Lease end: '.$tenant->lease_expiry_date->format('d/m/Y');
        }
        if ($tenant->lease_expiry_reminder_days !== null) {
            $parts[] = "Expiry reminder: {$tenant->lease_expiry_reminder_days} days before end";
        }
        if ($tenant->notes) {
            $parts[] = 'Notes: '.$tenant->notes;
        }
        if ($tenant->is_real_estate_managed) {
            $tenant->loadMissing('realEstateCompany');
            if ($tenant->realEstateCompany) {
                $parts[] = 'Managed by: '.$tenant->realEstateCompany->name;
            }
        }

        return $parts === [] ? 'Synced from tenant record.' : implode('. ', $parts);
    }
}
