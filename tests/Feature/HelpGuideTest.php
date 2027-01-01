<?php

use App\Models\User;
use App\Support\HelpGuide;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config(['admin.email' => 'primary-admin@example.test']);
});

it('requires sign in for the help guide and panel', function () {
    $this->get(route('help.index'))->assertRedirect(route('login'));
    $this->get(route('help.panel'))->assertRedirect(route('login'));
});

it('shows the help button and panel in the top bar', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('profile.edit'))
        ->assertOk()
        ->assertSee('data-help-trigger', false)
        ->assertSee('data-help-route="profile.edit"', false);
});

it('lists every general topic in the full guide for viewers', function () {
    $viewer = User::factory()->viewer()->create();
    $response = $this->actingAs($viewer)->get(route('help.index'))->assertOk();

    $response->assertDontSee('data-help-panel', false);

    foreach (app(HelpGuide::class)->visibleTo($viewer) as $topic) {
        $response->assertSee('data-help-topic="'.$topic['slug'].'"', false);
    }
});

it('shows admin topics only to the primary administrator', function () {
    $staff = User::factory()->staff()->create();
    $admin = User::factory()->create(['email' => 'primary-admin@example.test']);

    $this->actingAs($staff)->get(route('help.index'))->assertDontSee('data-help-topic="managing-users"', false);
    $this->actingAs($staff)->get(route('help.panel', ['topic' => 'managing-users']))->assertNotFound();
    $this->actingAs($staff)->get(route('help.panel', ['route' => 'admin.users.index']))
        ->assertOk()
        ->assertDontSee('Managing users');

    $this->actingAs($admin)->get(route('help.index'))->assertSee('data-help-topic="managing-users"', false);
    $this->actingAs($admin)->get(route('help.panel', ['route' => 'admin.users.index']))
        ->assertSee('data-help-current="managing-users"', false);
});

it('opens the most relevant topic for the current page', function (string $route, ?string $tab, string $expected) {
    $this->actingAs(User::factory()->create())
        ->get(route('help.panel', ['route' => $route, 'tab' => $tab]))
        ->assertOk()
        ->assertSee('data-help-current="'.$expected.'"', false);
})->with([
    ['dashboard', null, 'dashboard'],
    ['bank-accounts.transactions.page', null, 'bank-reconciliation'],
    ['bank-accounts.unmatched-lines.page', null, 'bank-reconciliation'],
    ['bank-accounts.rules.index', null, 'bank-rules'],
    ['bank-accounts.index', null, 'bank-accounts'],
    ['financial-reports.gst', null, 'gst-report'],
    ['financial-reports.profit-loss', null, 'financial-reports'],
    ['financial-reports.aged-receivables', null, 'aged-receivables'],
    ['financial-reports.aged-payables', null, 'aged-payables'],
    ['business-entities.rent-invoices.index', null, 'rent-invoices'],
    ['business-entities.show', 'tab_notes', 'business-entities'],
    ['business-entities.show', 'tab_bank_accounts', 'bank-reconciliation'],
    ['business-entities.assets.show', 'tab_leases', 'rent-invoices'],
]);

it('has a topic for every page in the main navigation', function (string $route) {
    $admin = User::factory()->make(['email' => 'primary-admin@example.test']);

    expect(app(HelpGuide::class)->forContext($admin, $route))->not->toBeEmpty();
})->with([
    'dashboard', 'business-entities.index', 'assets.index', 'persons.index', 'tenants.index', 'financial-reports.ato-lodgements',
    'bank-accounts.index', 'transactions.index', 'invoices.index', 'chart-of-accounts.index', 'vendors.index',
    'financial-reports.journal-entries.index', 'financial-reports.journal-report', 'financial-reports.gst', 'financial-reports.profit-loss',
    'financial-reports.balance-sheet', 'financial-reports.trial-balance', 'financial-reports.cash-flow', 'financial-reports.account-transactions',
    'financial-reports.entity-summary',
    'bank-accounts.overview', 'bills-tasks.index', 'emails.index', 'financial-reports.index', 'portfolio.index',
    'financial-reports.aged-receivables', 'financial-reports.aged-payables',
    'admin.users.index', 'profile.edit',
]);

it('covers draft bills and aged payables in the guide', function () {
    $viewer = User::factory()->viewer()->create();

    $this->actingAs($viewer)
        ->get(route('help.index'))
        ->assertOk()
        ->assertSee('data-help-topic="aged-payables"', false)
        ->assertSee('Aged payables')
        ->assertSee('Drafts');

    $this->actingAs($viewer)
        ->get(route('help.panel', ['route' => 'financial-reports.gst']))
        ->assertOk()
        ->assertSee('G1 Total sales')
        ->assertSee('Pre-lodge checklist')
        ->assertSee('GST account check')
        ->assertSee('After timing items');

    $this->actingAs($viewer)
        ->get(route('help.panel', ['route' => 'financial-reports.profit-loss']))
        ->assertOk()
        ->assertSee('By month')
        ->assertSee('up to 12 months')
        ->assertSee('Prior month');

    $this->actingAs($viewer)
        ->get(route('help.panel', ['route' => 'financial-reports.journal-report']))
        ->assertOk()
        ->assertSee('data-help-current="journal-report"', false)
        ->assertSee('Open source')
        ->assertSee('Disposals');

    $this->actingAs($viewer)
        ->get(route('help.panel', ['route' => 'transactions.index']))
        ->assertOk()
        ->assertSee('ledger lock')
        ->assertSee('Comments can still be saved');

    $this->actingAs($viewer)
        ->get(route('help.panel', ['route' => 'financial-reports.aged-payables']))
        ->assertOk()
        ->assertSee('data-help-current="aged-payables"', false)
        ->assertSee('unpaid approved bills');
});

it('lists recent changes in the new updates guide', function () {
    $viewer = User::factory()->viewer()->create();

    $this->actingAs($viewer)
        ->get(route('help.index'))
        ->assertOk()
        ->assertSee('data-help-topic="new-updates"', false)
        ->assertSee('New updates')
        ->assertSee('1 January 2027')
        ->assertSee('Sell a car or other depreciable asset')
        ->assertSee('DISP-');

    $this->actingAs($viewer)
        ->get(route('help.panel', ['route' => 'help.index']))
        ->assertOk()
        ->assertSee('data-help-current="new-updates"', false);
});

it('covers selling a depreciable asset and closing an entity in the guide', function () {
    $viewer = User::factory()->viewer()->create();

    $this->actingAs($viewer)
        ->get(route('help.panel', ['route' => 'business-entities.assets.edit']))
        ->assertOk()
        ->assertSee('data-help-current="assets-and-leases"', false)
        ->assertSee('Sale Date')
        ->assertSee('Sale Proceeds')
        ->assertSee('Loss on Disposal of Assets')
        ->assertSee('DISP-');

    $this->actingAs($viewer)
        ->get(route('help.panel', ['route' => 'business-entities.show']))
        ->assertOk()
        ->assertSee('Assets are not marked Sold')
        ->assertDontSee('marks its assets as Sold');
});

it('covers the current reconcile tools in the bank help', function () {
    $viewer = User::factory()->viewer()->create();

    $this->actingAs($viewer)
        ->get(route('help.panel', ['route' => 'bank-accounts.unmatched-lines.page']))
        ->assertOk()
        ->assertSee('data-help-current="bank-reconciliation"', false)
        ->assertSee('Apply to selected')
        ->assertSee('Save coding')
        ->assertSee('Discuss with accountant')
        ->assertSee('Paired with Loan repayment')
        ->assertSee('Payee, Reference and Balance are optional')
        ->assertSee('search by description, date, amount, payee, or reference')
        ->assertDontSee('href="#cash-coding"', false);
});

it('covers amount order and transfer rules in the bank rules help', function () {
    $viewer = User::factory()->viewer()->create();

    $this->actingAs($viewer)
        ->get(route('help.panel', ['route' => 'bank-accounts.rules.index']))
        ->assertOk()
        ->assertSee('data-help-current="bank-rules"', false)
        ->assertSee('Amount equals')
        ->assertSee('tries rules from the top of the list')
        ->assertSee('Add a transfer rule')
        ->assertSee('Update rule')
        ->assertSee('Other bank account');
});

it('hides the shortcut to the page the user is already on', function () {
    $this->actingAs(User::factory()->create());

    $this->get(route('help.panel', ['route' => 'dashboard']))->assertDontSee('Open Dashboard');
    $this->get(route('help.panel', ['route' => 'invoices.index', 'topic' => 'dashboard']))->assertSee('Open Dashboard');
});

it('offers all topics when a page has no guide', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('help.panel', ['route' => 'unknown.page']))
        ->assertOk()
        ->assertSee('There is no guide for this page yet.')
        ->assertSee('Getting started');
});

it('keeps every link and page mapping in the guide valid', function () {
    $guide = app(HelpGuide::class);
    $topics = $guide->all();
    $routeNames = collect(Route::getRoutes()->getRoutesByName())->keys();

    expect($topics)->toHaveCount(count(glob(resource_path('help/*.md'))));

    foreach ($topics as $topic) {
        expect($topic['summary'])->not->toBe('', "{$topic['slug']} needs a summary")
            ->and($topic['body'])->not->toBe('');

        if ($topic['link'] !== null) {
            expect($topic['link_url'])->not->toBeNull("{$topic['slug']}: bad link {$topic['link']}");
        }

        foreach ($topic['routes'] as $pattern) {
            expect($routeNames->contains(fn (string $name): bool => Str::is($pattern, $name)))
                ->toBeTrue("{$topic['slug']}: no route matches {$pattern}");
        }

        foreach ($topic['tabs'] as $tab) {
            [$route, $tabId] = array_pad(explode('#', $tab, 2), 2, '');
            expect($routeNames)->toContain($route)
                ->and($tabId)->toStartWith('tab_');
        }

        preg_match_all('/\]\((route|help):([^)\s]+)\)/', $topic['body'], $links, PREG_SET_ORDER);
        foreach ($links as [, $scheme, $target]) {
            $resolves = $scheme === 'help' ? $topics->has($target) : $guide->routeUrl($target) !== null;
            expect($resolves)->toBeTrue("{$topic['slug']}: broken link {$scheme}:{$target}");
        }

        expect($topic['body'])->not->toContain('](#', "{$topic['slug']}: in-page hash links do not resolve in the help panel");
    }
});

it('renders markdown safely and drops links it cannot resolve', function () {
    $directory = storage_path('framework/testing/help-'.Str::random(8));
    File::ensureDirectoryExists($directory);
    File::put($directory.'/05-sample.md', implode("\r\n", [
        '---', 'title: Sample: topic', '---',
        '**Bold** <script>alert(1)</script> [Home](route:dashboard) [Gone](route:missing.route) [Hidden](help:secret)',
    ]));
    File::put($directory.'/06-secret.md', "---\ntitle: Secret\nadmin_only: true\n---\nBody");

    try {
        $guide = new HelpGuide($directory);
        $user = User::factory()->make();
        $topic = $guide->all()->get('sample');
        $html = $guide->render($topic, $user);

        expect($topic['title'])->toBe('Sample: topic')
            ->and($topic['category'])->toBe('General')
            ->and($guide->visibleTo($user)->keys()->all())->toBe(['sample'])
            ->and($html)->toContain('<strong>Bold</strong>')
            ->toContain('href="'.route('dashboard').'"')
            ->toContain('Gone')
            ->not->toContain('<script')
            ->not->toContain('missing.route')
            ->not->toContain('#secret');
    } finally {
        File::deleteDirectory($directory);
    }
});
