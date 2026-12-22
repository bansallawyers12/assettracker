<?php

use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\User;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['security.headers.force_https' => false]);
});

it('refuses to delete unused system accounts and deposits paid', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $gst = ChartOfAccount::query()->where('account_code', '1140')->firstOrFail();
    $deposits = ChartOfAccount::query()->where('account_code', '1150')->firstOrFail();

    $this->actingAs($user)
        ->deleteJson(route('chart-of-accounts.destroy', $gst))
        ->assertUnprocessable()
        ->assertJsonPath('success', false);

    $this->actingAs($user)
        ->deleteJson(route('chart-of-accounts.destroy', $deposits))
        ->assertUnprocessable()
        ->assertJsonPath('success', false);

    expect(ChartOfAccount::query()->whereKey($gst->id)->exists())->toBeTrue()
        ->and(ChartOfAccount::query()->whereKey($deposits->id)->exists())->toBeTrue()
        ->and($gst->fresh()->toSpaPayload(0, 0)['can_delete'])->toBeFalse()
        ->and($deposits->fresh()->isSystemAccount())->toBeTrue();
});

it('still deletes an unused non-system account', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $account = ChartOfAccount::query()->create([
        'account_code' => '5999',
        'account_name' => 'Temporary Expense',
        'account_type' => 'expense',
        'account_category' => 'other_expense',
        'is_active' => true,
        'opening_balance' => 0,
        'current_balance' => 0,
    ]);

    $this->actingAs($user)
        ->deleteJson(route('chart-of-accounts.destroy', $account))
        ->assertSuccessful()
        ->assertJsonPath('success', true);

    expect(ChartOfAccount::query()->whereKey($account->id)->exists())->toBeFalse();
});

it('rejects a category that does not match the account type', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson(route('chart-of-accounts.store'), [
            'account_code' => '5998',
            'account_name' => 'Mismatched Expense',
            'account_type' => 'expense',
            'account_category' => 'current_asset',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['account_category']);
});

it('keeps deposits paid active', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $account = ChartOfAccount::query()->where('account_code', '1150')->firstOrFail();

    $this->actingAs($user)
        ->putJson(route('chart-of-accounts.update', $account), [
            'account_code' => $account->account_code,
            'account_name' => $account->account_name,
            'account_type' => $account->account_type,
            'account_category' => $account->account_category,
            'description' => $account->description,
            'is_active' => '0',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['is_active']);

    expect($account->fresh()->is_active)->toBeTrue();
});

it('offers unused firm accounts as parents on the entity chart', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'Parent Options Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '4 Parent St',
        'registered_email' => 'coa-parent@example.test',
        'phone_number' => '0400000006',
        'user_id' => $user->id,
    ]);

    $bank = ChartOfAccount::query()->where('account_code', '1100')->firstOrFail();
    $entry = JournalEntry::query()->create([
        'business_entity_id' => $entity->id,
        'entry_date' => '2026-08-15',
        'reference_number' => 'COA-PARENT-001',
        'description' => 'Entity journal',
        'total_debit' => 50,
        'total_credit' => 50,
        'is_posted' => true,
        'created_by' => $user->id,
    ]);
    JournalLine::query()->create([
        'journal_entry_id' => $entry->id,
        'chart_of_account_id' => $bank->id,
        'debit_amount' => 50,
        'credit_amount' => 0,
    ]);
    JournalLine::query()->create([
        'journal_entry_id' => $entry->id,
        'chart_of_account_id' => ChartOfAccount::query()->where('account_code', '3190')->value('id'),
        'debit_amount' => 0,
        'credit_amount' => 50,
    ]);

    $response = $this->actingAs($user)
        ->get(route('business-entities.financial-reports.chart-of-accounts', $entity));

    $response->assertOk();
    $listed = collect($response->viewData('accountsPayload'))->pluck('account_code');
    $parents = collect($response->viewData('parentAccountsPayload'))->pluck('account_code');

    expect($listed)->toContain('1100')
        ->and($listed)->not->toContain('1150')
        ->and($parents)->toContain('1150')
        ->and($parents)->toContain('1140');
});

it('links firm chart rows to account transactions and entity charts', function () {
    $this->seed(ChartOfAccountSeeder::class);
    $user = User::factory()->create();
    $entity = BusinessEntity::create([
        'legal_name' => 'Private Code Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '8 Private St',
        'registered_email' => 'coa-private@example.test',
        'phone_number' => '0400000007',
        'user_id' => $user->id,
    ]);
    ChartOfAccount::query()->create([
        'business_entity_id' => $entity->id,
        'account_code' => '2600',
        'account_name' => 'Private Liability',
        'account_type' => 'liability',
        'account_category' => 'long_term_liability',
        'is_active' => true,
        'opening_balance' => 0,
        'current_balance' => 0,
    ]);

    $this->actingAs($user)
        ->get(route('chart-of-accounts.index'))
        ->assertOk()
        ->assertSee('Search code or name', false)
        ->assertSee('ledgerUrl(account)', false)
        ->assertSee('showWorkspaceConfirm', false)
        ->assertSee('Entity-only accounts:', false)
        ->assertSee('Private Code Trust', false)
        ->assertSee('This is a firm account. Saving changes it for every company.', false);
});
