<?php

use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\JournalEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AgedPayablesReportService;
use Database\Seeders\ChartOfAccountSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function draftBillEntity(): BusinessEntity
{
    return BusinessEntity::create([
        'legal_name' => 'Draft Bill Trust',
        'entity_type' => 'Trust',
        'status' => 'Active',
        'registered_address' => '1 Test Street',
        'registered_email' => 'draft-bill@example.test',
        'phone_number' => '0400000000',
    ]);
}

it('keeps a draft bill out of aged payables and bills to pay until it is unpaid', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $user = User::factory()->create();
    $entity = draftBillEntity();
    $expenseAccount = ChartOfAccount::query()->where('account_code', '5900')->first()
        ?? ChartOfAccount::query()->where('account_type', 'expense')->first();

    $this->actingAs($user)
        ->post(route('business-entities.transactions.store', $entity), [
            'date' => '2026-12-15',
            'payment_status' => 'draft',
            'due_date' => '2026-12-20',
            'lines' => [
                [
                    'direction' => 'expense',
                    'chart_of_account_id' => $expenseAccount?->id,
                    'amount' => '330.00',
                    'description' => 'Council rates draft',
                    'gst_basis' => 'none',
                    'transaction_type' => 'valuation_and_rates',
                ],
            ],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $transaction = Transaction::query()->where('business_entity_id', $entity->id)->sole();

    expect($transaction->payment_status)->toBe('draft')
        ->and($transaction->postsToLedger())->toBeFalse()
        ->and(JournalEntry::query()->where('source_type', Transaction::class)->where('source_id', $transaction->id)->exists())->toBeFalse();

    $payables = app(AgedPayablesReportService::class)->report([(int) $entity->id]);
    expect($payables['totals']['total'])->toBe(0.0);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertSee('Bills to pay')
        ->assertDontSee('$330.00');

    $this->actingAs($user)
        ->get(route('bills-tasks.index', ['tab' => 'unpaid']))
        ->assertSuccessful()
        ->assertDontSee('Council rates draft');

    $this->actingAs($user)
        ->get(route('bills-tasks.index', ['tab' => 'drafts']))
        ->assertSuccessful()
        ->assertSee('Council rates draft');

    $transaction->update(['payment_status' => 'unpaid']);

    $payables = app(AgedPayablesReportService::class)->report([(int) $entity->id]);
    expect($payables['totals']['total'])->toBe(330.0);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertSuccessful()
        ->assertSee('Council rates draft');

    $this->actingAs($user)
        ->get(route('bills-tasks.index', ['tab' => 'unpaid']))
        ->assertSuccessful()
        ->assertSee('Council rates draft');
});

it('posts a draft bill after it is marked paid', function () {
    $this->seed(ChartOfAccountSeeder::class);

    $entity = draftBillEntity();
    $transaction = Transaction::create([
        'business_entity_id' => $entity->id,
        'date' => '2026-12-15',
        'amount' => 80,
        'description' => 'Draft then paid',
        'transaction_type' => 'other_expenses',
        'payment_status' => 'draft',
        'due_date' => '2026-12-20',
    ]);

    expect(JournalEntry::query()->where('source_type', Transaction::class)->where('source_id', $transaction->id)->exists())->toBeFalse();

    $transaction->update([
        'payment_status' => 'paid',
        'paid_at' => '2026-12-21',
        'payment_channel' => Transaction::PAYMENT_CHANNEL_CASH,
        'paid_by' => 'cash',
    ]);

    expect(JournalEntry::query()->where('source_type', Transaction::class)->where('source_id', $transaction->id)->where('is_posted', true)->exists())->toBeTrue();
});
