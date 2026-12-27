<?php

use App\Models\User;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/** A user calling the API (and the MCP server) with a token that carries `$abilities`. */
function apiUser(array $abilities = ['read', 'write']): User
{
    $user = User::factory()->create();
    Sanctum::actingAs($user, $abilities);

    return $user;
}

/** The tool's result: `structuredContent` on success, `isError` and the sentence in `content` on a refusal. */
function mcpTool(string $name, array $arguments = []): TestResponse
{
    return test()->postJson(route('api.mcp'), [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => $name, 'arguments' => $arguments],
    ])->assertOk();
}

function mcpRefusal(TestResponse $response): string
{
    $response->assertJsonPath('result.isError', true);

    return (string) $response->json('result.content.0.text');
}
