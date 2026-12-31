<?php

namespace App\Support;

use App\Models\BusinessEntity;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Remembers the entity chosen in the header switcher.
 * Dashboard, invoices, and transactions follow this choice.
 */
final class WorkingEntityScope
{
    public const SESSION_KEY = 'working_entity_id';

    public function selectedId(): ?int
    {
        $entity = $this->selectedEntity();

        return $entity?->id;
    }

    public function selectedEntity(): ?BusinessEntity
    {
        $storedId = session(self::SESSION_KEY);

        if (! is_numeric($storedId) || (int) $storedId < 1) {
            $this->forget();

            return null;
        }

        $entity = $this->options()->firstWhere('id', (int) $storedId);

        if (! $entity instanceof BusinessEntity) {
            $this->forget();

            return null;
        }

        return $entity;
    }

    /**
     * @return Collection<int, BusinessEntity>
     */
    public function options(): Collection
    {
        return BusinessEntity::query()
            ->operationalEntities()
            ->orderBy('legal_name')
            ->get(['id', 'legal_name', 'entity_type']);
    }

    public function remember(?int $entityId): bool
    {
        if ($entityId === null) {
            $this->forget();

            return true;
        }

        $allowed = $this->options()->contains(fn (BusinessEntity $entity): bool => (int) $entity->id === $entityId);

        if (! $allowed) {
            return false;
        }

        session([self::SESSION_KEY => $entityId]);

        return true;
    }

    /**
     * Use an explicit page filter when present, otherwise the remembered header choice.
     * Choosing All entities or one entity on the page also updates the header.
     */
    public function idFromRequest(Request $request, string $key): ?int
    {
        if (! $request->exists($key)) {
            return $this->selectedId();
        }

        $raw = $request->input($key);

        if ($raw === null || $raw === '') {
            $this->forget();

            return null;
        }

        if (! is_numeric($raw) || (int) $raw < 1) {
            return $this->selectedId();
        }

        $entityId = (int) $raw;

        if (! $this->remember($entityId)) {
            return $this->selectedId();
        }

        return $entityId;
    }

    public function forget(): void
    {
        session()->forget(self::SESSION_KEY);
    }
}
