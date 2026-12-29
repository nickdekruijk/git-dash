<?php

use App\Models\GithubConnection;
use App\Models\ShareToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeGitHub;

uses(RefreshDatabase::class);

test('a share link opens without a password and shows only its own repository', function () {
    $this->travelTo('2026-06-15 12:00:00');
    GithubConnection::factory()->create(['name' => 'work']);
    $share = ShareToken::factory()->create(['connection' => 'work', 'repository' => 'acme/website']);
    new FakeGitHub([
        FakeGitHub::commit('2026-06-10T09:00:00Z', 'acme/website', 'Fix the header'),
        FakeGitHub::commit('2026-06-11T09:00:00Z', 'acme/api', 'Add an endpoint'),
    ]);

    $response = $this->get(route('share', $share->token));

    $response->assertOk()->assertSee('Fix the header')->assertDontSee('Add an endpoint');
});

test('an unknown share link returns 404', function () {
    $this->get(route('share', 'unknown'))->assertNotFound();
});

test('a share link returns 404 once its connection is gone', function () {
    $share = ShareToken::factory()->create(['connection' => 'gone']);

    $this->get(route('share', $share->token))->assertNotFound();
});

test('a share link with a rejected token does not point the visitor to the connections page', function () {
    GithubConnection::factory()->create(['name' => 'work']);
    $share = ShareToken::factory()->create(['connection' => 'work']);
    new FakeGitHub(rejectsToken: true);

    $response = $this->get(route('share', $share->token));

    $response->assertOk()->assertSee('Invalid GitHub credentials')->assertDontSee('Connections page');
});
