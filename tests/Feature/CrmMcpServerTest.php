<?php

use App\Http\Middleware\EnsureAccountActive;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('registers the crm mcp web endpoint', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => $route->uri() === 'mcp/crm');

    expect($routes)->not->toBeEmpty()
        ->and($routes->contains(fn ($route) => in_array('POST', $route->methods(), true)))->toBeTrue()
        ->and($routes->first(fn ($route) => in_array('POST', $route->methods(), true))?->gatherMiddleware())
        ->toContain('auth:sanctum')
        ->toContain(EnsureAccountActive::class)
        ->toContain('throttle:mcp');
});

it('rejects unauthenticated mcp requests', function () {
    $this->postJson('/mcp/crm', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-03-26',
            'capabilities' => (object) [],
            'clientInfo' => [
                'name' => 'pest',
                'version' => '1.0.0',
            ],
        ],
    ])->assertUnauthorized();
});

it('allows sanctum authenticated mcp initialize requests', function () {
    $user = User::factory()->create();
    $token = $user->createToken('mcp')->plainTextToken;

    $this->withToken($token)
        ->postJson('/mcp/crm', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-03-26',
                'capabilities' => (object) [],
                'clientInfo' => [
                    'name' => 'pest',
                    'version' => '1.0.0',
                ],
            ],
        ])
        ->assertSuccessful()
        ->assertJsonPath('result.serverInfo.name', 'CRM Server');
});

it('rejects mcp requests from deactivated accounts', function () {
    $user = User::factory()->create(['is_active' => false]);
    $token = $user->createToken('mcp')->plainTextToken;

    $this->withToken($token)
        ->postJson('/mcp/crm', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-03-26',
                'capabilities' => (object) [],
                'clientInfo' => [
                    'name' => 'pest',
                    'version' => '1.0.0',
                ],
            ],
        ])
        ->assertUnauthorized();
});

it('allows sanctum authenticated mcp discover requests', function () {
    $user = User::factory()->create();
    $token = $user->createToken('mcp')->plainTextToken;

    $this->withToken($token)
        ->postJson('/mcp/crm', crmMcpModernRequest('server/discover'), crmMcpModernHeaders('server/discover'))
        ->assertSuccessful()
        ->assertJsonPath('result.supportedVersions.0', '2026-07-28');
});

it('lists crm tools for modern mcp clients', function () {
    $user = User::factory()->create();
    $token = $user->createToken('mcp')->plainTextToken;

    $response = $this->withToken($token)
        ->postJson('/mcp/crm', crmMcpModernRequest('tools/list'), crmMcpModernHeaders('tools/list'))
        ->assertSuccessful();

    expect(collect($response->json('result.tools'))->pluck('name')->all())
        ->toContain('search-contacts-tool')
        ->toContain('get-contact-tool')
        ->toContain('list-overdue-follow-ups-tool')
        ->toContain('log-note-tool')
        ->toContain('log-follow-up-tool');
});

/**
 * @param  array<string, mixed>  $params
 * @return array<string, mixed>
 */
function crmMcpModernRequest(string $method, array $params = [], int $id = 1): array
{
    return [
        'jsonrpc' => '2.0',
        'id' => $id,
        'method' => $method,
        'params' => [
            ...$params,
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => (object) [],
            ],
        ],
    ];
}

/**
 * @return array<string, string>
 */
function crmMcpModernHeaders(string $method): array
{
    return [
        'MCP-Protocol-Version' => '2026-07-28',
        'Mcp-Method' => $method,
    ];
}
