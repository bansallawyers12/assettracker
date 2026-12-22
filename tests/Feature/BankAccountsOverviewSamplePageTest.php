<?php

use App\Http\Controllers\Dev\BankAccountsOverviewSampleController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('registers the local bank accounts overview sample route', function () {
    if (! app()->environment('local')) {
        expect(Route::has('dev.bank-accounts-overview-sample.show'))->toBeFalse();

        return;
    }

    expect(Route::has('dev.bank-accounts-overview-sample.show'))->toBeTrue()
        ->and(route('dev.bank-accounts-overview-sample.show'))->toContain('/dev/bank-accounts-overview-sample');
});

it('includes sample overview cards for cash offset and loan accounts', function () {
    $html = file_get_contents(resource_path('views/dev/bank-accounts-overview-sample.blade.php'));

    expect($html)->toContain('Sample preview only')
        ->and($html)->toContain('data-bank-overview-card')
        ->and($html)->toContain('data-bank-overview-attention')
        ->and($html)->toContain('Balance in books')
        ->and($html)->toContain('Balance difference')
        ->and($html)->toContain('No statement yet')
        ->and($html)->toContain("\$account['is_loan'] ? 'Apply' : 'Reconcile'")
        ->and($html)->toContain('Review applied')
        ->and($html)->toContain('Review reconciled')
        ->and($html)->toContain('data-bank-entries-stale-warning')
        ->and($html)->toContain('Bank entries are more than 3 months old')
        ->and($html)->toContain('data-bank-overview-holder-filter')
        ->and($html)->toContain('All holders')
        ->and($html)->toContain('onchange="this.form.submit()"')
        ->and($html)->toContain('Review difference')
        ->and($html)->toContain('$showReconciledBadge');
});

it('renders sample cards from the overview controller', function () {
    $user = User::factory()->make([
        'id' => 1,
    ]);

    $this->actingAs($user);

    $html = app()->call([app(BankAccountsOverviewSampleController::class), 'show'])
        ->render();

    expect($html)->toContain('Sample preview only')
        ->and($html)->toContain('Westpac Business One')
        ->and($html)->toContain('219 South GHC Loan')
        ->and($html)->toContain('Apply 2 items')
        ->and($html)->toContain('Reconcile 8 items')
        ->and($html)->toContain('No statement yet')
        ->and($html)->toContain('****4733')
        ->and($html)->toContain('Needs attention')
        ->and($html)->toContain('Bank entries are more than 3 months old')
        ->and($html)->toContain('Last entry '.now()->subMonths(4)->format('j M Y'))
        ->and($html)->toContain('entries older than 3 months')
        ->and($html)->toContain('Review difference')
        ->and($html)->toContain('Westpac Reserve')
        ->and($html)->not->toContain('Reconcile 0 items')
        ->and($html)->not->toContain('Apply 0 items')
        ->and($html)->toContain('View holder')
        ->and($html)->toContain('Maanya Street Pty Ltd · Entity')
        ->and($html)->toContain('Ajay Bansal · Person');
});

it('filters the sample overview to the selected holder', function () {
    $user = User::factory()->make([
        'id' => 1,
    ]);

    $this->actingAs($user);
    request()->query->set('holder', 'ajay-bansal');

    $html = app()->call([app(BankAccountsOverviewSampleController::class), 'show'])
        ->render();

    expect($html)->toContain('Personal Everyday')
        ->and($html)->toContain('Ajay Bansal')
        ->and($html)->toContain('Import statement')
        ->and($html)->not->toContain('Westpac Business One')
        ->and($html)->not->toContain('ANZ Operating');

    preg_match('/<h3[^>]*>\s*Personal Everyday\s*<\/h3>.*?<\/article>/s', $html, $matches);

    expect($matches[0] ?? '')->toContain('Import statement')
        ->and($matches[0] ?? '')->toContain('Bank entries are more than 3 months old')
        ->and($matches[0] ?? '')->not->toContain('Reconciled');
});

it('hides review reconciled when a sample account has no statement', function () {
    $user = User::factory()->make([
        'id' => 1,
    ]);

    $this->actingAs($user);

    $html = app()->call([app(BankAccountsOverviewSampleController::class), 'show'])
        ->render();

    expect($html)->toContain('Macquarie Saver')
        ->and($html)->toContain('Import statement');

    preg_match('/<h3[^>]*>\s*Macquarie Saver\s*<\/h3>.*?<\/article>/s', $html, $matches);

    expect($matches[0] ?? '')->toContain('Import statement')
        ->and($matches[0] ?? '')->not->toContain('Review reconciled');
});

it('renders the sample overview for an authenticated user when local', function () {
    if (! app()->environment('local') || ! Route::has('dev.bank-accounts-overview-sample.show')) {
        expect(Route::has('dev.bank-accounts-overview-sample.show'))->toBeFalse();

        return;
    }

    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('dev.bank-accounts-overview-sample.show'))
        ->assertOk()
        ->assertSee('Sample preview only')
        ->assertSee('Westpac Business One')
        ->assertSee('Bank entries are more than 3 months old')
        ->assertSee('View holder')
        ->assertSee('All holders')
        ->assertSee('Bank overview');
});
