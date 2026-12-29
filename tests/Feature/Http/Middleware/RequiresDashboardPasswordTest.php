<?php

use App\Models\GithubConnection;
use App\Models\ShareToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeGitHub;

uses(RefreshDatabase::class);

/** Send an action from a page that is open in a browser, through the real update endpoint of Livewire. */
function callFromPage(TestResponse $page, string $method, array $params = []): TestResponse
{
    preg_match('/wire:snapshot="([^"]+)"/', $page->getContent(), $snapshot);

    return test()->withHeaders(['X-Livewire' => '1'])->postJson(app('livewire')->getUpdateUri(), [
        'components' => [[
            'snapshot' => html_entity_decode($snapshot[1], ENT_QUOTES),
            'updates' => [],
            'calls' => [['method' => $method, 'params' => $params, 'metadata' => []]],
        ]],
    ]);
}

test('a page that is still open after signing out goes to the login page', function () {
    $connection = GithubConnection::factory()->default()->create();
    $page = $this->withSession(['dashboard_authed' => true])->get('/connections')->assertOk();
    $this->post('/logout');

    $response = callFromPage($page, 'deleteConnection', [$connection->id]);

    $response->assertRedirect(route('login'));
    $this->assertModelExists($connection);
});

test('a signed in owner deletes a connection from the page', function () {
    $connection = GithubConnection::factory()->default()->create();
    $page = $this->withSession(['dashboard_authed' => true])->get('/connections')->assertOk();

    $response = callFromPage($page, 'deleteConnection', [$connection->id]);

    $response->assertOk();
    $this->assertModelMissing($connection);
});

test('a share link keeps working without a password', function () {
    new FakeGitHub;
    GithubConnection::factory()->create(['name' => 'work']);
    $page = $this->get(route('share', ShareToken::factory()->create(['connection' => 'work'])->token))->assertOk();

    callFromPage($page, 'closeCommit')->assertOk();
});
