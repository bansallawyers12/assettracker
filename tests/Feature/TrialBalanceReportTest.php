<?php

use App\Models\BankAccount;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Transaction;
use App\Models\User;
use App\Services\FinancialReportService;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function trialBalanceEntity(string $legalName = 'Trial Balance Pty Ltd'): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => $legalName,
        'entity_type' => 'Company',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'trial-balance@example.test',
        'phone_number' => '0400000000',
    ]);
}

function trialBalanceBank(BusinessEntity $entity): BankAccount
{
    return BankAccount::create([
        'business_entity_id' => $entity->id,
        'bank_name' => 'Test Bank',
        'bsb' => '123456',
        'account_number' => '12345678',
        'account_name' => 'Operating',
        'account_purpose' => BankAccount::PURPOSE_GENERAL,
    ]);
}

it('balances debits and credits and rolls prior year profit into earnings', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $entity = trialBalanceEntity();
    $bank = trialBalanceBank($entity);

    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2025-08-10',
        'paid_at' => '2025-08-10',
        'amount' => 110,
        'description' => 'Prior year rent',
        'transaction_type' => 'rental_income',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'gst_status' => 'gst_free',
    ]);

    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-08-10',
        'paid_at' => '2026-08-10',
        'amount' => 50,
        'description' => 'Current year water',
        'transaction_type' => 'water_service_expenses',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'gst_status' => 'gst_free',
    ]);

    $report = app(FinancialReportService::class)->generateTrialBalance($entity->id, '2026-08-31');

    expect($report['balanced'])->toBeTrue()
        ->and($report['total_debit'])->toEqual($report['total_credit']);

    $prior = collect($report['rows'])->firstWhere('account_name', "Prior years' earnings");
    expect($prior)->not->toBeNull()
        ->and($prior['credit'])->toEqual(110.0);

    $water = collect($report['rows'])->firstWhere('account_code', '5100');
    expect($water)->not->toBeNull()
        ->and($water['debit'])->toEqual(50.0);
});

it('excludes journals after the as-at date', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $entity = trialBalanceEntity('Cutoff Pty Ltd');
    $bank = trialBalanceBank($entity);

    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-09-15',
        'paid_at' => '2026-09-15',
        'amount' => 80,
        'description' => 'Later expense',
        'transaction_type' => 'other_expenses',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'gst_status' => 'gst_free',
    ]);

    $before = app(FinancialReportService::class)->generateTrialBalance($entity->id, '2026-09-01');
    $after = app(FinancialReportService::class)->generateTrialBalance($entity->id, '2026-09-30');

    expect(collect($before['rows'])->firstWhere('account_code', '1100'))->toBeNull()
        ->and(collect($after['rows'])->firstWhere('account_code', '1100'))->not->toBeNull();
});

it('includes an inactive account that still has a balance', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $entity = trialBalanceEntity('Inactive Account Pty Ltd');
    $bank = trialBalanceBank($entity);

    Transaction::create([
        'business_entity_id' => $entity->id,
        'bank_account_id' => $bank->id,
        'date' => '2026-08-10',
        'paid_at' => '2026-08-10',
        'amount' => 40,
        'description' => 'Expense on later-inactive account',
        'transaction_type' => 'other_expenses',
        'payment_status' => 'paid',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_BANK_ACCOUNT,
        'gst_status' => 'gst_free',
    ]);

    $account = ChartOfAccount::query()->where('account_code', '5900')->firstOrFail();
    $account->update(['is_active' => false]);

    $report = app(FinancialReportService::class)->generateTrialBalance($entity->id, '2026-08-31');
    $row = collect($report['rows'])->firstWhere('account_code', '5900');

    expect($row)->not->toBeNull()
        ->and($row['is_active'])->toBeFalse()
        ->and($row['debit'])->toEqual(40.0);
});

it('shows the trial balance report and csv export', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $entity = trialBalanceEntity('Report Page Pty Ltd');

    $this->actingAs($user)
        ->get(route('financial-reports.trial-balance', [
            'scope' => 'selected',
            'entity_ids' => [$entity->id],
            'as_of_date' => '2026-08-31',
        ]))
        ->assertSuccessful()
        ->assertSee('Trial Balance')
        ->assertSee('Prior years');

    $this->actingAs($user)
        ->get(route('financial-reports.trial-balance', [
            'scope' => 'selected',
            'entity_ids' => [$entity->id],
            'as_of_date' => '2026-08-31',
            'format' => 'csv',
        ]))
        ->assertSuccessful()
        ->assertHeader('content-type', 'text/csv; charset=UTF-8');
});
