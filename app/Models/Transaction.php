<?php

namespace App\Models;

use App\Support\TransactionCashParts;
use App\Support\TransactionPayerResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;

class Transaction extends Model
{
    public const TYPE_SPLIT = 'split';

    public const TYPE_INVOICE_PAYMENT = 'invoice_payment';

    public const TYPE_INTERNAL_TRANSFER = 'internal_transfer';

    public const PAYMENT_CHANNEL_BANK_ACCOUNT = 'bank_account';

    public const PAYMENT_CHANNEL_DIRECTOR_FUNDS = 'director_funds';

    public const PAYMENT_CHANNEL_EXTERNAL_THIRD_PARTY = 'external_third_party';

    public const PAYMENT_CHANNEL_CASH = 'cash';

    public const PAYMENT_STATUS_DRAFT = 'draft';

    public const PAYMENT_STATUS_UNPAID = 'unpaid';

    public const PAYMENT_STATUS_PAID = 'paid';

    /**
     * @return list<string>
     */
    public static function paymentStatuses(): array
    {
        return [
            self::PAYMENT_STATUS_DRAFT,
            self::PAYMENT_STATUS_UNPAID,
            self::PAYMENT_STATUS_PAID,
        ];
    }

    protected $fillable = [
        'business_entity_id', 'asset_id', 'related_entity_id', 'date', 'amount', 'description', 'vendor_id', 'vendor_name',
        'transaction_type', 'gst_amount', 'gst_status', 'gst_basis', 'receipt_path', 'document_id',
        'bank_account_id', 'counterpart_bank_account_id', 'transfer_group_id',
        'tracking_category_id', 'tracking_sub_category_id',
        'chart_of_account_id',
        'invoice_number', 'payment_status', 'due_date', 'paid_at', 'payment_method', 'payment_channel',
        'paid_by', 'payment_document_id',
        'subject_to_bas', 'is_flagged', 'comments',
    ];

    protected $casts = [
        'date' => 'date',
        'due_date' => 'date',
        'paid_at' => 'date',
        'amount' => 'decimal:2',
        'gst_amount' => 'decimal:2',
        'subject_to_bas' => 'boolean',
        'is_flagged' => 'boolean',
        'expense_gst_on_clearing' => 'boolean',
    ];

    protected $attributes = [
        'payment_channel' => self::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'subject_to_bas' => false,
        'is_flagged' => false,
        'comments' => null,
    ];

    /** Income transaction types */
    public static $incomeTypes = [
        'sales_revenue' => 'Sales Revenue',
        'rental_income' => 'Rental Income',
        'reimbursement_of_expenses' => 'Reimbursement of Expenses',
        'interest_income' => 'Interest Income',
        'other_income' => 'Other Income',
        'asset_sales' => 'Asset Sales',
        'director_loan_in' => 'Director Loan In',
        // Programmatic / import — not shown in normal type pickers
        'invoice_payment' => 'Invoice payment (AR receipt)',
        'loan_drawdown' => 'Loan Drawdown',
        'equity_contribution' => 'Equity Contribution',
        'income_tax_refund' => 'Income Tax Refund',
        // Legacy / import aliases
        'grants_subsidies' => 'Grants & Subsidies',
        'sales_to_related_party' => 'Sales to Related Party',
        'directors_loans_to_company' => 'Director Loan from Director (import)',
    ];

    /**
     * Expense transaction types.
     *
     * @var array<string, string>
     */
    public static $expenseTypes = [
        'water_service_expenses' => 'Water Service Expenses',
        'management_fees' => 'Management Fees',
        'legal_expenses' => 'Legal Expenses',
        'land_tax' => 'Land Tax',
        'valuation_and_rates' => 'Valuation & Rates',
        'oc_fees' => 'OC Fees',
        'repairs_maintenance' => 'Repairs & Maintenance',
        'wages_salaries' => 'Wages & Salaries',
        'wages_superannuation' => 'Wages & Superannuation (combined)',
        'superannuation' => 'Superannuation',
        'payg_payment' => 'PAYG Payment',
        'bas_payments' => 'BAS / Tax Payment',
        'income_tax_payment' => 'Income Tax Payment',
        'asic_payment' => 'ASIC Payment',
        'other_expenses' => 'Other Expenses',
        'asset_purchase' => 'Asset Purchase',
        'other_personal_expenses' => 'Other / Personal Expenses',
        'director_loan_out' => 'Director Loan Out',
        'director_loan_repayment' => 'Director Loan Repayment',
        // Legacy / import aliases
        'cogs' => 'Cost of Goods Sold',
        'capital_expenditure' => 'Capital Expenditure',
        'rent_utilities' => 'Rent & Utilities',
        'marketing_advertising' => 'Marketing & Advertising',
        'travel_expenses' => 'Travel Expenses',
        'loan_repayments' => 'Loan Repayment',
        'loan_interest' => 'Loan Interest',
        'loan_fees' => 'Loan Fees',
        'directors_fees' => 'Directors Fees',
        'rent_to_related_party' => 'Rent to Related Party',
        'purchases_from_related_party' => 'Purchase from Related Party',
        'repayment_directors_loans' => 'Director Loan Repayment (import)',
        'company_loans_to_directors' => 'Loan to Director (import)',
    ];

    /**
     * Non-P&L bank movements between entity accounts (e.g. offset ↔ loan).
     * Direction is chosen on the form / statement sign — not by this map alone.
     *
     * @var array<string, string>
     */
    public static $transferTypes = [
        self::TYPE_INTERNAL_TRANSFER => 'Internal Transfer',
    ];

    /**
     * All transaction types merged. Always available — no DB query needed.
     * Use this instead of $transactionTypes directly in validation and views.
     */
    public static function allTypes(): array
    {
        return array_merge(static::$incomeTypes, static::$expenseTypes, static::$transferTypes);
    }

    public static function isInternalTransfer(string $type): bool
    {
        return $type === self::TYPE_INTERNAL_TRANSFER;
    }

    /**
     * Interest and fees charged to the loan (capitalised). Not a cash payment.
     */
    public static function isCapitalizedLoanCharge(string $type): bool
    {
        return in_array($type, ['loan_interest', 'loan_fees'], true);
    }

    /**
     * Loan-ledger types funded by long-term loans (4000), not Bank/Cash.
     * Asset Purchase adds the charge to the property and to the loan balance.
     */
    public static function fundsFromLoanLiability(string $type): bool
    {
        return self::isCapitalizedLoanCharge($type) || $type === 'asset_purchase';
    }

    /**
     * A loan-ledger repayment with no other chart account (or coded to the loan itself)
     * is a memo: the cash journal is the offset Internal transfer. A repayment coded to
     * another chart account posts that account against the loan and is not a memo.
     */
    public function isLoanLedgerMemoRepayment(): bool
    {
        if ($this->transaction_type !== 'loan_repayments'
            || ! $this->bankAccount?->isLoanLedgerAccount()) {
            return false;
        }

        if ($this->chart_of_account_id === null) {
            return true;
        }

        $chart = ChartOfAccount::query()->find($this->chart_of_account_id);
        if ($chart === null) {
            return true;
        }

        $loanCode = (string) config('financial.report_accounts.long_term_loans', '4000');

        return trim((string) $chart->account_code) === $loanCode;
    }

    /**
     * Transaction types accepted when creating activity from a loan statement.
     *
     * @return array<string, string>
     */
    public static function loanActivityTypes(): array
    {
        return [
            'loan_repayments' => self::$expenseTypes['loan_repayments'],
            'loan_interest' => self::$expenseTypes['loan_interest'],
            'loan_fees' => self::$expenseTypes['loan_fees'],
        ];
    }

    /**
     * Types allowed when creating or classifying activity on a loan-purpose account.
     * Income tax payment and refund are not picker options; a 0510 chart selection resolves to them and must still save.
     *
     * @return array<string, string>
     */
    public static function loanLedgerAllowedTypes(): array
    {
        return self::loanActivityTypes()
            + ['asset_purchase' => self::$expenseTypes['asset_purchase']]
            + self::directorLoanPickerTypeMap()
            + [
                'income_tax_payment' => self::$expenseTypes['income_tax_payment'],
                'income_tax_refund' => self::$incomeTypes['income_tax_refund'],
            ];
    }

    /**
     * Interest, fees, and repayments that belong on the loan ledger — not on offset cash.
     *
     * @return list<string>
     */
    public static function loanEconomicTypes(): array
    {
        return [
            'loan_repayments',
            'loan_interest',
            'loan_fees',
        ];
    }

    /**
     * Whether this type may be saved on the given bank account.
     * Loan ledgers only allow loan activity, asset purchase, and director loan in/out; offset cash
     * rejects loan economics. An existing legacy type may be kept on edit.
     */
    public static function isAllowedOnBankAccount(
        ?BankAccount $bankAccount,
        string $type,
        ?string $existingType = null
    ): bool {
        if ($bankAccount === null) {
            return true;
        }

        if ($bankAccount->isLoanLedgerAccount()) {
            if (array_key_exists($type, self::loanLedgerAllowedTypes())) {
                return true;
            }

            return $existingType !== null && $existingType !== '' && $type === $existingType;
        }

        if ($bankAccount->isOffsetCashAccount() && in_array($type, self::loanEconomicTypes(), true)) {
            return $existingType !== null && $existingType !== '' && $type === $existingType;
        }

        return true;
    }

    /**
     * User-facing reason when {@see isAllowedOnBankAccount()} rejects a type.
     */
    public static function bankAccountTypeRestrictionMessage(?BankAccount $bankAccount): string
    {
        if ($bankAccount?->isOffsetCashAccount()) {
            return 'Loan interest, fees, and repayments must be recorded on the loan account, not the offset account. Use Internal transfer for money moved between offset and loan.';
        }

        return 'Loan activity must use Loan Interest, Loan Fees, Loan Repayment, Asset Purchase, or Director Loan In/Out.';
    }

    /**
     * Create-type options when importing a loan-purpose account statement.
     *
     * @return array<string, array<string, string>>
     */
    public static function loanActivityTypeSelectGroups(): array
    {
        return [
            'Loan activity' => self::loanActivityTypes(),
            'Property' => [
                'asset_purchase' => self::$expenseTypes['asset_purchase'],
            ],
            'Director & related party' => self::directorLoanPickerTypeMap(),
        ];
    }

    /**
     * @return array<string, array<string, string>>
     */
    public static function typeSelectGroupsForBankAccount(BankAccount $bankAccount): array
    {
        if ($bankAccount->isLoanLedgerAccount()) {
            return self::loanActivityTypeSelectGroups();
        }

        $groups = self::typeSelectGroups();

        // Offset is cash: never offer loan_* types (use Internal transfer + loan ledger).
        if ($bankAccount->isOffsetCashAccount()) {
            unset($groups['Loan']);
        }

        return $groups;
    }

    /**
     * Picker groups for forms, preserving a legacy or current type on edit screens.
     *
     * @return array<string, array<string, string>>
     */
    public static function typeSelectGroupsForDisplay(?string $currentType = null, ?BankAccount $bankAccount = null): array
    {
        $groups = $bankAccount
            ? self::typeSelectGroupsForBankAccount($bankAccount)
            : self::typeSelectGroups();

        if ($currentType === null || $currentType === '') {
            return $groups;
        }

        foreach ($groups as $types) {
            if (array_key_exists($currentType, $types)) {
                return $groups;
            }
        }

        $allTypes = self::allTypes();
        if (! array_key_exists($currentType, $allTypes)) {
            return $groups;
        }

        return [
            'Current' => [$currentType => $allTypes[$currentType]],
        ] + $groups;
    }

    /**
     * Grouped options for transaction type select (label => key => display).
     *
     * @return array<string, array<string, string>>
     */
    public static function typeSelectGroups(): array
    {
        return [
            'Income' => [
                'sales_revenue' => self::$incomeTypes['sales_revenue'],
                'rental_income' => self::$incomeTypes['rental_income'],
                'reimbursement_of_expenses' => self::$incomeTypes['reimbursement_of_expenses'],
                'interest_income' => self::$incomeTypes['interest_income'],
                'other_income' => self::$incomeTypes['other_income'],
                'asset_sales' => self::$incomeTypes['asset_sales'],
                'grants_subsidies' => self::$incomeTypes['grants_subsidies'],
                'sales_to_related_party' => self::$incomeTypes['sales_to_related_party'],
            ],
            'Tax & payroll' => [
                'wages_salaries' => self::$expenseTypes['wages_salaries'],
                'wages_superannuation' => self::$expenseTypes['wages_superannuation'],
                'superannuation' => self::$expenseTypes['superannuation'],
                'payg_payment' => self::$expenseTypes['payg_payment'],
                'bas_payments' => self::$expenseTypes['bas_payments'],
                'asic_payment' => self::$expenseTypes['asic_payment'],
            ],
            'Property & operating' => [
                'water_service_expenses' => self::$expenseTypes['water_service_expenses'],
                'management_fees' => self::$expenseTypes['management_fees'],
                'legal_expenses' => self::$expenseTypes['legal_expenses'],
                'land_tax' => self::$expenseTypes['land_tax'],
                'valuation_and_rates' => self::$expenseTypes['valuation_and_rates'],
                'oc_fees' => self::$expenseTypes['oc_fees'],
                'repairs_maintenance' => self::$expenseTypes['repairs_maintenance'],
                'rent_utilities' => self::$expenseTypes['rent_utilities'],
                'marketing_advertising' => self::$expenseTypes['marketing_advertising'],
                'travel_expenses' => self::$expenseTypes['travel_expenses'],
            ],
            'Director & related party' => [
                'director_loan_in' => self::$incomeTypes['director_loan_in'],
                'director_loan_out' => self::$expenseTypes['director_loan_out'],
                'directors_fees' => self::$expenseTypes['directors_fees'],
                'rent_to_related_party' => self::$expenseTypes['rent_to_related_party'],
                'purchases_from_related_party' => self::$expenseTypes['purchases_from_related_party'],
            ],
            'Loan' => [
                'loan_repayments' => self::$expenseTypes['loan_repayments'],
                'loan_interest' => self::$expenseTypes['loan_interest'],
                'loan_fees' => self::$expenseTypes['loan_fees'],
            ],
            'Banking' => [
                self::TYPE_INTERNAL_TRANSFER => self::$transferTypes[self::TYPE_INTERNAL_TRANSFER],
            ],
            'Other' => [
                'other_expenses' => self::$expenseTypes['other_expenses'],
                'other_personal_expenses' => self::$expenseTypes['other_personal_expenses'],
                'asset_purchase' => self::$expenseTypes['asset_purchase'],
                'capital_expenditure' => self::$expenseTypes['capital_expenditure'],
                'cogs' => self::$expenseTypes['cogs'],
            ],
        ];
    }

    /**
     * Hidden director-loan aliases — kept for existing rows and posting; not shown on new-entry pickers.
     * director_loan_repayment posts the same as director_loan_out (Dr 2500).
     *
     * @return list<string>
     */
    public static function legacyImportDirectorLoanTypes(): array
    {
        return [
            'director_loan_repayment',
            'directors_loans_to_company',
            'repayment_directors_loans',
            'company_loans_to_directors',
        ];
    }

    /**
     * Director-loan types shown when creating new transactions (in vs out only).
     *
     * @return list<string>
     */
    public static function directorLoanPickerTypes(): array
    {
        return [
            'director_loan_in',
            'director_loan_out',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function directorLoanPickerTypeMap(): array
    {
        return array_intersect_key(
            self::allTypes(),
            array_flip(self::directorLoanPickerTypes())
        );
    }

    /**
     * All director-loan types (picker + legacy), for related-entity validation and JS.
     *
     * @return list<string>
     */
    public static function directorLoanRelatedPartyTypes(): array
    {
        return array_merge(
            self::directorLoanPickerTypes(),
            self::legacyImportDirectorLoanTypes(),
        );
    }

    /**
     * Transaction types intended for the dedicated balance-sheet entry form
     * (capital / asset purchase and director loan movements — not day-to-day P&L).
     *
     * @return array<string, string>
     */
    public static function balanceSheetTypes(): array
    {
        return [
            'asset_purchase' => self::$expenseTypes['asset_purchase'],
            'capital_expenditure' => self::$expenseTypes['capital_expenditure'],
            'director_loan_in' => self::$incomeTypes['director_loan_in'],
            'director_loan_out' => self::$expenseTypes['director_loan_out'],
        ];
    }

    /**
     * @return array<string, array<string, string>>
     */
    public static function balanceSheetTypeSelectGroups(): array
    {
        $types = self::balanceSheetTypes();

        return [
            'Capital & assets' => [
                'asset_purchase' => $types['asset_purchase'],
                'capital_expenditure' => $types['capital_expenditure'],
            ],
            'Director & related party' => [
                'director_loan_in' => $types['director_loan_in'],
                'director_loan_out' => $types['director_loan_out'],
            ],
        ];
    }

    /**
     * Payment channels that fund the books via director/entity loan (2500),
     * not company bank cash. Bank account and external third party are excluded.
     */
    public static function usesDirectorLoanFundingChannel(?string $channel): bool
    {
        return in_array($channel, [
            self::PAYMENT_CHANNEL_DIRECTOR_FUNDS,
            self::PAYMENT_CHANNEL_CASH,
        ], true);
    }

    /**
     * Label for the Account column when no bank account is linked.
     * Cross-entity paid_by shows the paying entity; otherwise director-funds style
     * funding (covers director_funds, cash, and legacy null-bank channels) with GL 2500.
     */
    public function nonBankFundingAccountLabel(): string
    {
        if (is_string($this->paid_by) && preg_match('/^be:\d+$/', $this->paid_by)) {
            $label = TransactionPayerResolver::paidByLabel($this->paid_by);

            return $label !== '' ? $label : 'Related entity';
        }

        return 'Director funds (2500)';
    }

    /**
     * Short hint that director_funds / cash fund via Director / Entity Loan 2500.
     */
    public static function nonBankFundingGlHint(): string
    {
        return 'Director funds and Cash post to Director / Entity Loan (2500), not Bank/Cash 1100.';
    }

    /**
     * Payment channels allowed for balance-sheet entries (never bank account).
     *
     * @return array<string, string>
     */
    public static function nonBankPaymentChannels(): array
    {
        return array_filter(
            self::$paymentChannels,
            fn (string $key): bool => $key !== self::PAYMENT_CHANNEL_BANK_ACCOUNT,
            ARRAY_FILTER_USE_KEY
        );
    }

    /** Transaction types used for entity summary “Super Paid” row. */
    public static function superPaymentTypes(): array
    {
        return ['superannuation', 'wages_superannuation'];
    }

    /** Transaction types for a future PAYG row. BAS remittances are not PAYG. */
    public static function paygPaymentTypes(): array
    {
        return ['payg_payment'];
    }

    /**
     * Cash paid to the ATO for GST. These settle GST already recorded on
     * sales and purchases, so they are not purchases and not PAYG.
     *
     * @return list<string>
     */
    public static function gstRemittanceTypes(): array
    {
        return ['bas_payments'];
    }

    /**
     * Paid movements that are neither sales nor purchases on the GST worksheet.
     * PAYG and BAS remittances are excluded separately.
     *
     * @return list<string>
     */
    public static function gstWorksheetExcludedTypes(): array
    {
        return [
            'director_loan_in',
            'directors_loans_to_company',
            'loan_drawdown',
            'equity_contribution',
            'director_loan_out',
            'director_loan_repayment',
            'repayment_directors_loans',
            'company_loans_to_directors',
            'loan_repayments',
            'loan_interest',
            'loan_fees',
            'income_tax_payment',
            'income_tax_refund',
            self::TYPE_INTERNAL_TRANSFER,
        ];
    }

    /** Payment method options */
    public static $paymentMethods = [
        'bank_transfer' => 'Bank Transfer',
        'cash' => 'Cash',
        'card' => 'Card',
        'bpay' => 'BPAY',
        'other' => 'Other',
    ];

    /**
     * Payment channel options.
     *
     * @var array<string, string>
     */
    public static $paymentChannels = [
        self::PAYMENT_CHANNEL_BANK_ACCOUNT => 'Bank account',
        self::PAYMENT_CHANNEL_DIRECTOR_FUNDS => 'Director funds (loan 2500)',
        self::PAYMENT_CHANNEL_EXTERNAL_THIRD_PARTY => 'External third party',
        self::PAYMENT_CHANNEL_CASH => 'Cash (loan 2500)',
    ];

    /** GST status display labels */
    public static $gstStatusLabels = [
        'included' => 'Included',
        'excluded' => 'Excluded',
        'gst_free' => 'GST Free',
        'collected' => 'Collected',
        'input_credit' => 'Input Credit',
    ];

    /** How the amount relates to GST (10%) */
    public static $gstBasisLabels = [
        'inclusive' => 'GST inclusive (total includes 10% GST)',
        'exclusive' => 'GST exclusive (10% added on top)',
        'manual' => 'Manual GST (enter amount from invoice — use for mixed rates)',
    ];

    /** @var list<string> */
    public static array $gstBasisValues = ['inclusive', 'exclusive', 'manual'];

    /**
     * Derive direction ('income' or 'expense') from a transaction type key.
     * Internal transfers default to expense (money leaving this account); pass
     * $statementAmount when matching a bank line so the sign wins.
     */
    public static function directionFromType(string $type, ?float $statementAmount = null): string
    {
        if (static::isInternalTransfer($type)) {
            if ($statementAmount !== null) {
                return $statementAmount >= 0 ? 'income' : 'expense';
            }

            return 'expense';
        }

        return array_key_exists($type, static::$incomeTypes) ? 'income' : 'expense';
    }

    /**
     * Purchase GST on rows created after the cutover debits 2100.
     * Rows that already existed stay false and keep debiting 1140.
     */
    public function postsExpenseGstToClearing(): bool
    {
        return (bool) $this->expense_gst_on_clearing;
    }

    public function isSplit(): bool
    {
        return $this->transaction_type === self::TYPE_SPLIT
            || ($this->relationLoaded('lines') && $this->lines->count() > 1);
    }

    /**
     * True when this row is linked to a bank statement line (import create or later match).
     */
    public function isLinkedToBankStatement(): bool
    {
        if ($this->relationLoaded('bankStatementEntries')) {
            return $this->bankStatementEntries->isNotEmpty();
        }

        return $this->bankStatementEntries()->exists();
    }

    /**
     * Get the direction of this transaction instance.
     * Split headers use net of allocation cash (income − expense).
     */
    public function getDirectionAttribute(): string
    {
        if ($this->transaction_type === self::TYPE_SPLIT || ($this->relationLoaded('lines') && $this->lines->isNotEmpty())) {
            return $this->splitNetDirection();
        }

        return static::directionFromType((string) $this->transaction_type);
    }

    /**
     * Net bank direction for a split: income when income cash ≥ expense cash.
     */
    public function splitNetDirection(): string
    {
        if (! $this->relationLoaded('lines')) {
            $this->load('lines');
        }

        $net = TransactionCashParts::netFromLineCash(
            $this->lines->map(fn (TransactionLine $line) => [
                'direction' => $line->direction,
                'cash' => $line->cashParts()['cash'],
            ])->all()
        );

        return $net >= 0 ? 'income' : 'expense';
    }

    /**
     * Signed cash flow from the bank account's perspective (positive = money in).
     * Uses matched statement lines when present; otherwise infers from transaction direction.
     */
    public function bankAccountSignedAmount(): float
    {
        if ($this->relationLoaded('bankStatementEntries')) {
            if ($this->bankStatementEntries->isNotEmpty()) {
                return round((float) $this->bankStatementEntries->sum(
                    fn (BankStatementEntry $entry) => (float) $entry->amount
                ), 2);
            }
        } elseif ($this->bankStatementEntries()->exists()) {
            return round((float) $this->bankStatementEntries()->sum('amount'), 2);
        }

        $amount = abs((float) $this->amount);

        // Use the direction accessor for splits (needs lines); otherwise type map avoids N+1.
        $direction = $this->transaction_type === self::TYPE_SPLIT
            || ($this->relationLoaded('lines') && $this->lines->isNotEmpty())
            ? $this->direction
            : static::directionFromType((string) $this->transaction_type);

        return $direction === 'income' ? $amount : -$amount;
    }

    /**
     * @return array{cash: float, net: float, gst: float}
     */
    public function cashParts(): array
    {
        return TransactionCashParts::resolve(
            (float) $this->amount,
            $this->gst_amount !== null ? (float) $this->gst_amount : null,
            $this->gst_basis
        );
    }

    public function lines(): HasMany
    {
        return $this->hasMany(TransactionLine::class)->orderBy('sort_order')->orderBy('id');
    }

    public function getPaidByDisplayAttribute(): string
    {
        return TransactionPayerResolver::paidByLabel($this->paid_by);
    }

    public function getVendorDisplayAttribute(): ?string
    {
        return $this->vendor?->name ?? $this->vendor_name;
    }

    public function vendor()
    {
        return $this->belongsTo(Vendor::class);
    }

    public function bankAccount()
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function counterpartBankAccount()
    {
        return $this->belongsTo(BankAccount::class, 'counterpart_bank_account_id');
    }

    public function businessEntity()
    {
        return $this->belongsTo(BusinessEntity::class);
    }

    public function asset()
    {
        return $this->belongsTo(Asset::class);
    }

    public function receiptDocument()
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    public function paymentDocument()
    {
        return $this->belongsTo(Document::class, 'payment_document_id');
    }

    public function linkedDocuments(): BelongsToMany
    {
        return $this->belongsToMany(Document::class, 'transaction_document')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function receiptDocuments(): BelongsToMany
    {
        return $this->belongsToMany(Document::class, 'transaction_document')
            ->withPivot('role')
            ->wherePivot('role', 'receipt')
            ->withTimestamps();
    }

    public function paymentDocuments(): BelongsToMany
    {
        return $this->belongsToMany(Document::class, 'transaction_document')
            ->withPivot('role')
            ->wherePivot('role', 'payment')
            ->withTimestamps();
    }

    public function getReceiptUrlAttribute(): ?string
    {
        if (! $this->receipt_path) {
            return null;
        }

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('s3');

        return $disk->temporaryUrl($this->receipt_path, now()->addMinutes(30));
    }

    public function relatedEntity()
    {
        return $this->belongsTo(BusinessEntity::class, 'related_entity_id');
    }

    public function bankStatementEntries()
    {
        return $this->hasMany(BankStatementEntry::class);
    }

    public function invoicePaymentAllocations(): HasMany
    {
        return $this->hasMany(InvoicePaymentAllocation::class);
    }

    public function trackingCategory()
    {
        return $this->belongsTo(TrackingCategory::class);
    }

    public function trackingSubCategory()
    {
        return $this->belongsTo(TrackingSubCategory::class);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeUnmatched(Builder $query): Builder
    {
        return $query->whereNotIn('id', BankStatementEntry::pluck('transaction_id'));
    }

    /**
     * Approved bills waiting to be paid.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeAwaitingPayment(Builder $query): Builder
    {
        return $query->where('payment_status', self::PAYMENT_STATUS_UNPAID);
    }

    /**
     * Unpaid approved expense bills, matching Bills to pay and Aged payables.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeAwaitingExpensePayment(Builder $query): Builder
    {
        return $query->awaitingPayment()->expenseBill();
    }

    /**
     * Expense-direction bills, including split bills whose net cash is money out.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeExpenseBill(Builder $query): Builder
    {
        $incomeTypes = array_keys(static::$incomeTypes);

        return $query->where(function (Builder $outer) use ($incomeTypes) {
            $outer->where(function (Builder $plain) use ($incomeTypes) {
                $plain->where('transaction_type', '!=', self::TYPE_SPLIT)
                    ->whereNotIn('transaction_type', $incomeTypes);
            })->orWhereNull('transaction_type')->orWhere(function (Builder $split) {
                $split->where('transaction_type', self::TYPE_SPLIT)
                    ->whereRaw(static::splitNetCashSql().' < -0.005');
            });
        });
    }

    /**
     * Net cash for a split bill: income cash minus expense cash.
     */
    public static function splitNetCashSql(): string
    {
        $incomeList = collect(array_keys(static::$incomeTypes))
            ->map(fn (string $type): string => "'".str_replace("'", "''", $type)."'")
            ->implode(', ');

        $lineCashSql = 'CASE'
            .' WHEN COALESCE(transaction_lines.gst_amount, 0) <= 0 THEN transaction_lines.amount'
            ." WHEN transaction_lines.gst_basis = 'exclusive' THEN transaction_lines.amount + transaction_lines.gst_amount"
            .' ELSE transaction_lines.amount'
            .' END';

        return '(SELECT COALESCE(SUM(CASE'
            .' WHEN transaction_lines.transaction_type IN ('.$incomeList.') THEN '.$lineCashSql
            .' ELSE -('.$lineCashSql.')'
            .' END), 0) FROM transaction_lines WHERE transaction_lines.transaction_id = transactions.id)';
    }

    /**
     * Bills saved for checking, not yet treated as amounts owed.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeDraft(Builder $query): Builder
    {
        return $query->where('payment_status', self::PAYMENT_STATUS_DRAFT);
    }

    public function paymentStatus(): string
    {
        return $this->payment_status ?? self::PAYMENT_STATUS_PAID;
    }

    public function isDraftBill(): bool
    {
        return $this->paymentStatus() === self::PAYMENT_STATUS_DRAFT;
    }

    public function isAwaitingPayment(): bool
    {
        return $this->paymentStatus() === self::PAYMENT_STATUS_UNPAID;
    }

    public function postsToLedger(): bool
    {
        return $this->paymentStatus() === self::PAYMENT_STATUS_PAID;
    }
}
