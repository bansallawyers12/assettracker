<?php

namespace App\Models;

use App\Support\AustralianAddress;
use App\Support\FinancialYear;
use App\Traits\EncryptsAttributes;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

class BusinessEntity extends Model
{
    use EncryptsAttributes {
        EncryptsAttributes::setAttribute as setEncryptedAttribute;
    }

    /**
     * Fields encrypted at rest.
     * Columns must be TEXT (see migration encrypt_business_entity_sensitive_fields).
     * abn and acn are also mirrored to abn_hash / acn_hash for lookups and uniqueness.
     */
    protected $encrypted = ['tfn', 'abn', 'acn', 'corporate_key'];

    protected $fillable = [
        'legal_name',
        'trading_name',
        'entity_type',
        'trust_type',
        'trust_establishment_date',
        'trust_deed_date',
        'trust_deed_reference',
        'trust_vesting_date',
        'trust_vesting_conditions',
        'appointor_person_id',
        'appointor_entity_id',
        'abn',
        'acn',
        'tfn',
        'corporate_key',
        'registered_address',
        'registered_email',
        'phone_number',
        'asic_renewal_date',
        'bas_reporting_frequency',
        'uses_tax_agent',
        'gst_registered',
        'entity_tax_return_required',
        'user_id',
        'status',
        'closed_date',
        'closed_reason',
        'ledger_lock_date',
        'registration_date',
        'exclude_from_financial_reports',
    ];

    protected $hidden = ['abn_hash', 'acn_hash'];

    protected $casts = [
        'trust_establishment_date' => 'date',
        'trust_deed_date' => 'date',
        'trust_vesting_date' => 'date',
        'registration_date' => 'date',
        'closed_date' => 'date',
        'ledger_lock_date' => 'date',
        'asic_renewal_date' => 'datetime',
        'uses_tax_agent' => 'boolean',
        'gst_registered' => 'boolean',
        'entity_tax_return_required' => 'boolean',
        'exclude_from_financial_reports' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Override setAttribute to maintain HMAC hash columns alongside encrypted abn/acn.
     * The hash is computed from normalised digits (no formatting) so it is stable regardless
     * of how the user enters the value (e.g. "12 345 678 901" vs "12345678901").
     */
    public function setAttribute($key, $value): mixed
    {
        if ($key === 'abn') {
            $this->attributes['abn_hash'] = $this->computeAbnHash($value);
        }

        if ($key === 'acn') {
            $this->attributes['acn_hash'] = $this->computeAcnHash($value);
        }

        return $this->setEncryptedAttribute($key, $value);
    }

    private function computeAbnHash(mixed $abn): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $abn);
        $key = config('app.hash_pepper', config('app.key'));

        return $digits !== '' ? hash_hmac('sha256', $digits, $key) : null;
    }

    private function computeAcnHash(mixed $acn): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $acn);
        $key = config('app.hash_pepper', config('app.key'));

        return $digits !== '' ? hash_hmac('sha256', $digits, $key) : null;
    }

    /**
     * Operating entities that are still open (not closed).
     */
    public function scopeOpen($query)
    {
        return $query->whereNull('closed_date');
    }

    /**
     * Entities that have been closed via the close-entity workflow.
     */
    public function scopeClosedEntities($query)
    {
        return $query->whereNotNull('closed_date');
    }

    /**
     * Your operating companies/trusts (excludes tenancy/property-manager contacts and closed entities).
     */
    public function scopeOperationalEntities($query)
    {
        return $query->where('exclude_from_financial_reports', false)->open()->where(function ($query): void {
            $query->whereNull('status')->orWhere('status', '!=', 'Inactive');
        });
    }

    /**
     * Open companies marked Inactive. Hidden from lists and reports; records stay.
     */
    public function scopeInactiveEntities($query)
    {
        return $query->where('status', 'Inactive')->whereNull('closed_date');
    }

    /**
     * Same as operational entities — included on reports index and in reporting queries.
     */
    public function scopeForFinancialReports($query)
    {
        return $query->operationalEntities();
    }

    public function isTenancyContactOnly(): bool
    {
        return (bool) ($this->attributes['exclude_from_financial_reports'] ?? false);
    }

    public function isOperationalEntity(): bool
    {
        return ! $this->isTenancyContactOnly();
    }

    public function isClosed(): bool
    {
        return $this->closed_date !== null;
    }

    public function isInactive(): bool
    {
        return $this->status === 'Inactive';
    }

    /**
     * Short label for report entity pickers (trading name when set).
     */
    public function reportPickerLabel(): string
    {
        return $this->trading_name ?: $this->legal_name;
    }

    /**
     * Seller name printed on tenant invoices and payment emails.
     * Trusts with a corporate trustee use "{Trustee} as trustee for {Trust}".
     */
    public function invoiceSellerName(): string
    {
        $entityName = trim((string) $this->legal_name);

        if (! $this->isTrust()) {
            return $entityName;
        }

        $trusteeNames = $this->corporateTrusteeCompanies()
            ->map(fn (self $company): string => trim((string) $company->legal_name))
            ->filter()
            ->unique()
            ->values();

        if ($trusteeNames->isEmpty()) {
            return $entityName;
        }

        return $trusteeNames->join(' and ').' as trustee for '.$entityName;
    }

    /**
     * Exists rule limited to operating entities (excludes tenancy/property-manager contacts).
     *
     * Use query callbacks instead of ->where(..., false): when the rule is stringified for validation,
     * boolean false is serialized as an empty string and PostgreSQL rejects "" for a boolean column.
     */
    public static function ruleExistsOperational(string $column = 'id'): Exists
    {
        return Rule::exists('business_entities', $column)->using(
            fn ($query) => $query->where('exclude_from_financial_reports', false)->whereNull('closed_date')
        );
    }

    /**
     * Appointor company for a trust (operating entity, not a trust record).
     */
    public static function ruleExistsOperationalAppointorCompany(): Exists
    {
        return self::ruleExistsOperational()->using(
            fn ($query) => $query->where('entity_type', '!=', 'Trust')
        );
    }

    /**
     * Corporate trustee / company link: operating non-trust companies that are open.
     */
    public static function ruleExistsNonTrustCompany(): Exists
    {
        return self::ruleExistsOperational()->using(
            fn ($query) => $query->where('entity_type', '!=', 'Trust')->open()
        );
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function notes()
    {
        return $this->hasMany(Note::class, 'business_entity_id');
    }

    public function assets()
    {
        return $this->hasMany(Asset::class, 'business_entity_id');
    }

    public function commitments()
    {
        return $this->hasMany(Commitment::class, 'business_entity_id');
    }

    public function persons()
    {
        return $this->hasMany(EntityPerson::class, 'business_entity_id');
    }

    public function bankAccounts()
    {
        return $this->hasMany(BankAccount::class);
    }

    public function journalEntries()
    {
        return $this->hasMany(JournalEntry::class);
    }

    public function ledgerLockChanges()
    {
        return $this->hasMany(LedgerLockChange::class)->latest();
    }

    public function bankAccountLinks()
    {
        return $this->hasMany(BusinessEntityBankAccount::class);
    }

    /**
     * Bank accounts linked to this entity with one or more purposes (via pivot).
     */
    public function linkedBankAccounts()
    {
        return $this->belongsToMany(BankAccount::class, 'business_entity_bank_account')
            ->withPivot('purpose')
            ->withTimestamps();
    }

    /**
     * Purpose links for the entity bank accounts tab (pivot rows, with legacy fallback).
     *
     * @return Collection<int, BusinessEntityBankAccount>
     */
    public function bankAccountLinksForDisplay()
    {
        $links = $this->bankAccountLinks()
            ->with([
                'bankAccount' => fn ($query) => $query->withDeleteCounts()->with(['holderEntity', 'holderPerson', 'businessEntity']),
            ])
            ->get();

        if ($links->isNotEmpty()) {
            return $links
                ->sortBy(fn (BusinessEntityBankAccount $link) => $link->bankAccount?->account_name ?? '', SORT_NATURAL | SORT_FLAG_CASE)
                ->values();
        }

        return $this->bankAccounts()
            ->withDeleteCounts()
            ->with(['holderEntity', 'holderPerson', 'businessEntity'])
            ->whereIn('account_purpose', BankAccount::ENTITY_PURPOSES)
            ->orderBy('account_name')
            ->get()
            ->map(function (BankAccount $account) {
                $link = new BusinessEntityBankAccount([
                    'business_entity_id' => $this->id,
                    'bank_account_id' => $account->id,
                    'purpose' => $account->account_purpose,
                ]);
                $link->setRelation('bankAccount', $account);

                return $link;
            });
    }

    public function heldBankAccounts()
    {
        return $this->hasMany(BankAccount::class, 'holder_entity_id')
            ->where('holder_type', BankAccount::HOLDER_ENTITY);
    }

    public function transactions()
    {
        return $this->hasMany(Transaction::class);
    }

    public function reminders()
    {
        return $this->morphMany(Reminder::class, 'reminder');
    }

    /**
     * Get all pending reminders for the business entity.
     */
    public function pendingReminders()
    {
        return $this->reminders()->pending();
    }

    /**
     * Get all overdue reminders for the business entity.
     */
    public function overdueReminders()
    {
        return $this->reminders()->overdue();
    }

    /**
     * Get the contact lists for the business entity.
     */
    public function contactLists()
    {
        return $this->hasMany(ContactList::class);
    }

    public function documents()
    {
        return $this->hasMany(Document::class, 'business_entity_id');
    }

    public function documentCategories()
    {
        return $this->hasMany(DocumentCategory::class, 'business_entity_id');
    }

    public function mailMessages()
    {
        return $this->belongsToMany(MailMessage::class, 'business_entity_mail_message');
    }

    /**
     * Get the appointor person for this trust.
     */
    public function appointorPerson()
    {
        return $this->belongsTo(Person::class, 'appointor_person_id');
    }

    /**
     * Get the appointor entity for this trust.
     */
    public function appointorEntity()
    {
        return $this->belongsTo(BusinessEntity::class, 'appointor_entity_id');
    }

    /**
     * Get all active directors for this entity.
     */
    public function directors()
    {
        return $this->hasMany(EntityPerson::class, 'business_entity_id')
            ->where('role', 'Director')
            ->where('role_status', 'Active');
    }

    /**
     * Get all trustees for this trust (both person and entity trustees).
     */
    public function trustees()
    {
        return $this->hasMany(EntityPerson::class, 'business_entity_id')
            ->where('role', 'Trustee')
            ->where('role_status', 'Active');
    }

    /**
     * Display names for the Director / Trustee list column.
     * Trusts use active trustees; other entities use active directors.
     *
     * @return Collection<int, string>
     */
    public function directorOrTrusteeDisplayNames(): Collection
    {
        $appointments = $this->isTrust() ? $this->trustees : $this->directors;

        return $appointments
            ->map(function (EntityPerson $appointment) {
                if ($appointment->person) {
                    return $appointment->person->displayName();
                }

                if ($appointment->trusteeEntity) {
                    return $appointment->trusteeEntity->legal_name;
                }

                return null;
            })
            ->filter()
            ->unique()
            ->values();
    }

    /**
     * Registered address normalised for list/detail display (stored value unchanged).
     */
    public function formattedRegisteredAddress(): string
    {
        return AustralianAddress::formatForDisplay($this->registered_address);
    }

    /**
     * Get all beneficiaries for this trust.
     */
    public function beneficiaries()
    {
        return $this->hasMany(EntityPerson::class, 'business_entity_id')
            ->where('role', 'Beneficiary')
            ->where('role_status', 'Active');
    }

    /**
     * Check if this entity is a trust.
     */
    public function isTrust()
    {
        return $this->entity_type === 'Trust';
    }

    public function isCompany(): bool
    {
        return $this->entity_type === 'Company';
    }

    public static function asicRenewalDateLabel(): string
    {
        return 'ASIC annual review anniversary';
    }

    /**
     * Resolve ASIC annual review anniversary for a company.
     * Explicit override wins; otherwise defaults to registration date (ASIC's usual anniversary).
     * When the submitted/existing anniversary still matches the previous registration date and
     * registration has moved, follow the new registration (still-defaulted, not a Form 488 override).
     */
    public static function resolveAsicRenewalDate(
        ?string $entityType,
        ?string $asicRenewalDate,
        ?string $registrationDate,
        ?string $previousRegistrationDate = null,
    ): ?string {
        if ($entityType !== 'Company') {
            return null;
        }

        if (filled($asicRenewalDate)) {
            $stillDefaulted = filled($previousRegistrationDate)
                && $asicRenewalDate === $previousRegistrationDate
                && filled($registrationDate)
                && $registrationDate !== $asicRenewalDate;

            if ($stillDefaulted) {
                return $registrationDate;
            }

            return $asicRenewalDate;
        }

        return filled($registrationDate) ? $registrationDate : null;
    }

    /**
     * Operational companies without an ASIC annual review anniversary configured.
     *
     * @return Collection<int, self>
     */
    public static function companiesMissingAsicRenewalDate(): Collection
    {
        return self::query()
            ->operationalEntities()
            ->where('entity_type', 'Company')
            ->whereNull('asic_renewal_date')
            ->orderBy('legal_name')
            ->get();
    }

    /**
     * Company entities acting as corporate trustee for this trust.
     *
     * @return Collection<int, self>
     */
    public function corporateTrusteeCompanies(): Collection
    {
        if (! $this->isTrust()) {
            return collect();
        }

        return $this->trustees()
            ->with('trusteeEntity')
            ->get()
            ->pluck('trusteeEntity')
            ->filter()
            ->unique('id')
            ->values();
    }

    /**
     * Trusts for which this company is an active corporate trustee.
     *
     * @return Collection<int, self>
     */
    public function trustsWhereCorporateTrustee(): Collection
    {
        if (! $this->isCompany()) {
            return collect();
        }

        return EntityPerson::query()
            ->where('entity_trustee_id', $this->id)
            ->where('role', 'Trustee')
            ->where('role_status', 'Active')
            ->with('businessEntity')
            ->get()
            ->pluck('businessEntity')
            ->filter(fn ($entity) => $entity instanceof self
                && $entity->isTrust()
                && ! $entity->isClosed()
                && $entity->isOperationalEntity())
            ->unique('id')
            ->sortBy(fn (self $entity) => $entity->legal_name)
            ->values();
    }

    /**
     * Trust destinations for moving assets off this company (linked trustees first).
     *
     * @param  Collection<int, self>|null  $preferredTrusts  Preloaded trustee trusts to avoid a second query
     * @return Collection<int, self>
     */
    public function moveToTrustCandidates(?Collection $preferredTrusts = null): Collection
    {
        if (! $this->isCompany()) {
            return collect();
        }

        $preferredIds = ($preferredTrusts ?? $this->trustsWhereCorporateTrustee())
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return self::query()
            ->operationalEntities()
            ->where('entity_type', 'Trust')
            ->orderBy('legal_name')
            ->get()
            ->sortBy(function (self $trust) use ($preferredIds) {
                $preferred = in_array((int) $trust->id, $preferredIds, true) ? 0 : 1;

                return sprintf('%d-%s', $preferred, mb_strtolower((string) $trust->legal_name));
            })
            ->values();
    }

    /**
     * Validation rule: open, operational trust id.
     */
    public static function ruleExistsOperationalTrust(string $column = 'id'): Exists
    {
        return Rule::exists('business_entities', $column)->using(
            fn ($query) => $query
                ->where('exclude_from_financial_reports', false)
                ->whereNull('closed_date')
                ->where('entity_type', 'Trust')
        );
    }

    /**
     * UI label for registration_date (non-trust entities only).
     */
    public function registrationDateLabel(): string
    {
        return self::registrationDateLabelFor($this->entity_type);
    }

    public static function registrationDateLabelFor(?string $entityType): string
    {
        return match ($entityType) {
            'Company' => 'Registration date',
            'Sole Trader' => 'Commencement date',
            'Partnership' => 'Formation date',
            default => 'Registration date',
        };
    }

    /**
     * When the entity was formed: trust establishment or registration/commencement date.
     */
    public function formationDate(): ?Carbon
    {
        return $this->isTrust()
            ? $this->trust_establishment_date
            : $this->registration_date;
    }

    /**
     * Whether a registration or trust establishment date is stored (not a fallback).
     */
    public function hasExplicitFormationDate(): bool
    {
        return $this->formationDate() !== null;
    }

    /**
     * Formation date for compliance scoping: explicit date, else record created_at.
     */
    public function effectiveFormationDate(): ?Carbon
    {
        return $this->formationDate()?->copy()->startOfDay()
            ?? $this->created_at?->copy()->startOfDay();
    }

    /**
     * FY start of the first financial year in which this entity existed (partial year counts).
     */
    public function firstApplicableFyStart(): ?Carbon
    {
        $formation = $this->effectiveFormationDate();
        if ($formation === null) {
            return null;
        }

        return FinancialYear::forDate($formation)['start'];
    }

    /**
     * Whether ATO/ASIC obligations apply for the given financial year.
     * False when the entity was formed after the FY ended.
     */
    public function complianceAppliesForFinancialYear(Carbon|string $fyStart): bool
    {
        $formation = $this->effectiveFormationDate();
        if ($formation === null) {
            return true;
        }

        $normalizedStart = $fyStart instanceof Carbon
            ? FinancialYear::forDate($fyStart)['start']
            : FinancialYear::forDate(Carbon::parse($fyStart))['start'];
        $fyEnd = FinancialYear::forDate($normalizedStart)['end']->startOfDay();

        return $formation->lte($fyEnd);
    }

    /**
     * Effective BAS frequency: per-entity override, else app config (annual|quarterly|monthly).
     * Monthly falls back to quarterly slots until dedicated monthly types exist.
     */
    public function effectiveBasReportingFrequency(): string
    {
        $value = $this->bas_reporting_frequency;
        if (in_array($value, ['annual', 'quarterly', 'monthly'], true)) {
            return $value === 'monthly' ? 'quarterly' : $value;
        }

        $fallback = config('compliance.bas_mode', 'quarterly');

        return $fallback === 'quarterly' ? 'quarterly' : 'annual';
    }

    public function usesTaxAgent(): bool
    {
        return (bool) $this->uses_tax_agent;
    }

    public function isGstRegistered(): bool
    {
        return $this->gst_registered !== false;
    }

    public function requiresTaxReturn(): bool
    {
        return $this->entity_tax_return_required !== false;
    }

    public function requiresAsicStatement(): bool
    {
        return $this->isCompany();
    }

    /**
     * Anniversary date (month/day of asic_renewal_date) pinned to a calendar year.
     */
    public function asicAnniversaryInYear(int $year): ?Carbon
    {
        if ($this->entity_type !== null && ! $this->isCompany()) {
            return null;
        }

        if ($this->asic_renewal_date === null) {
            return null;
        }

        $month = (int) $this->asic_renewal_date->month;
        $day = (int) $this->asic_renewal_date->day;
        $daysInMonth = Carbon::create($year, $month, 1)->daysInMonth;

        return Carbon::create($year, $month, min($day, $daysInMonth))->startOfDay();
    }

    /**
     * Next ASIC annual-review due date from the stored anniversary (month/day).
     * Rolls forward to the next occurrence on or after $from (defaults to today).
     */
    public function nextAsicRenewalDueDate(?CarbonInterface $from = null): ?Carbon
    {
        $from = Carbon::parse($from ?? now())->startOfDay();

        foreach ([$from->year, $from->year + 1] as $year) {
            $candidate = $this->asicAnniversaryInYear($year);
            if ($candidate !== null && $candidate->gte($from)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Anniversary occurrence for reminder lists: overdue within $withinDays lookback,
     * or upcoming within $withinDays ahead (defaults to today).
     */
    public function asicRenewalDueDateInWindow(int $withinDays = 15, ?CarbonInterface $from = null): ?Carbon
    {
        $from = Carbon::parse($from ?? now())->startOfDay();
        $earliest = $from->copy()->subDays($withinDays);
        $cutoff = $from->copy()->addDays($withinDays);

        foreach ([$from->year - 1, $from->year, $from->year + 1] as $year) {
            $candidate = $this->asicAnniversaryInYear($year);
            if ($candidate !== null && $candidate->betweenIncluded($earliest, $cutoff)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * ASIC due date for profile sidebar: honour an explicit future stored anniversary;
     * otherwise prefer in-window overdue/soon, then the next rolled occurrence.
     */
    public function displayAsicRenewalDueDate(int $withinDays = 30, ?CarbonInterface $from = null): ?Carbon
    {
        if (! $this->isCompany() || $this->asic_renewal_date === null) {
            return null;
        }

        $from = Carbon::parse($from ?? now())->startOfDay();
        $stored = $this->asic_renewal_date->copy()->startOfDay();

        if ($stored->gt($from)) {
            return $stored;
        }

        return $this->asicRenewalDueDateInWindow($withinDays, $from)
            ?? $this->nextAsicRenewalDueDate($from);
    }

    /**
     * ASIC due date for dashboard / bills reminders when $withinDays is the look-ahead window.
     */
    public function asicRenewalDueDateForReminders(int $withinDays = 15, ?CarbonInterface $from = null): ?Carbon
    {
        $from = Carbon::parse($from ?? now())->startOfDay();
        $dueDate = $this->displayAsicRenewalDueDate($withinDays, $from);

        if ($dueDate === null) {
            return null;
        }

        $earliest = $from->copy()->subDays($withinDays);
        $cutoff = $from->copy()->addDays($withinDays);

        return $dueDate->betweenIncluded($earliest, $cutoff) ? $dueDate : null;
    }

    /**
     * Operational companies whose ASIC anniversary is overdue (within lookback)
     * or due within $withinDays.
     *
     * @return Collection<int, object{entity: self, due_date: Carbon}>
     */
    public static function upcomingAsicRenewalRows(int $withinDays = 15): Collection
    {
        return self::query()
            ->operationalEntities()
            ->where('entity_type', 'Company')
            ->whereNotNull('asic_renewal_date')
            ->get()
            ->map(function (self $entity) use ($withinDays) {
                $dueDate = $entity->asicRenewalDueDateForReminders($withinDays);
                if ($dueDate === null) {
                    return null;
                }

                return (object) [
                    'entity' => $entity,
                    'due_date' => $dueDate,
                ];
            })
            ->filter()
            ->sortBy(fn (object $row) => $row->due_date->timestamp)
            ->values();
    }

    public function complianceYearRecords()
    {
        return $this->hasMany(ComplianceYearRecord::class);
    }

    public static function formatAbn(?string $abn): string
    {
        if ($abn === null || $abn === '') {
            return '';
        }
        $digits = preg_replace('/\D/', '', $abn);
        if (strlen($digits) === 11) {
            return substr($digits, 0, 2).' '.substr($digits, 2, 3).' '.substr($digits, 5, 3).' '.substr($digits, 8, 3);
        }

        return $abn;
    }

    public static function formatAcn(?string $acn): string
    {
        if ($acn === null || $acn === '') {
            return '';
        }
        $digits = preg_replace('/\D/', '', $acn);
        if (strlen($digits) === 9) {
            return substr($digits, 0, 3).' '.substr($digits, 3, 3).' '.substr($digits, 6, 3);
        }

        return $acn;
    }

    public function registeredEmailIsPlaceholder(): bool
    {
        $e = trim((string) $this->registered_email);
        if ($e === '') {
            return true;
        }
        $lower = strtolower($e);

        if (str_contains($lower, 'example.invalid')) {
            return true;
        }

        // Typical import / doc placeholder domains (avoid matching "myexample.com" etc.)
        if (preg_match('/@(example\.(com|org|net|invalid|test)|localhost)\b/i', $e)) {
            return true;
        }

        return false;
    }

    public function phoneNumberIsPlaceholder(): bool
    {
        $raw = trim((string) $this->phone_number);
        if ($raw === '') {
            return true;
        }
        $p = preg_replace('/\D/', '', $raw);
        if ($p === '') {
            return true;
        }

        return (bool) preg_match('/^0+$/', $p);
    }
}
