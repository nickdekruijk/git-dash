<?php

use App\Livewire\Dashboard;
use App\Models\GithubConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\FakeGitHub;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-06-15 12:00:00');
});

test('the dashboard shows the commits and totals of the default connection', function () {
    GithubConnection::factory()->default()->create();
    new FakeGitHub([
        FakeGitHub::commit('2026-06-10T09:00:00Z', 'acme/website', 'Fix the header'),
        FakeGitHub::commit('2026-06-11T09:00:00Z', 'acme/api', 'Add an endpoint'),
    ]);

    $response = $this->withSession(['dashboard_authed' => true])->get('/');

    $response->assertOk()->assertSee('Fix the header')->assertSee('Add an endpoint')->assertSee('~1h');
});

test('a second visit reads the commits from the cache', function () {
    GithubConnection::factory()->default()->create();
    $github = new FakeGitHub([FakeGitHub::commit('2026-06-10T09:00:00Z')]);
    $this->withSession(['dashboard_authed' => true])->get('/')->assertSee('Fix the header');
    $requests = count($github->requests);

    $response = $this->withSession(['dashboard_authed' => true])->get('/');

    $response->assertOk()->assertSee('Fix the header');
    expect($github->requests)->toHaveCount($requests);
});

test('after an hour the commits come from the HTTP cache when GitHub has nothing new', function () {
    GithubConnection::factory()->default()->create();
    $github = new FakeGitHub([FakeGitHub::commit('2026-06-10T09:00:00Z')]);
    $this->withSession(['dashboard_authed' => true])->get('/')->assertSee('Fix the header');
    $this->travel(61)->minutes();

    $response = $this->withSession(['dashboard_authed' => true])->get('/');

    $response->assertOk()->assertSee('Fix the header');
    expect($github->notModified)->toBe(2);
});

test('the repositories tab groups the commits per repository', function () {
    GithubConnection::factory()->default()->create();
    new FakeGitHub([
        FakeGitHub::commit('2026-06-10T09:00:00Z', 'acme/website'),
        FakeGitHub::commit('2026-06-11T09:00:00Z', 'acme/website', 'Fix the footer'),
        FakeGitHub::commit('2026-06-11T09:00:00Z', 'acme/api'),
    ]);

    $component = Livewire::test(Dashboard::class)->set('view', 'repositories');

    $component->assertSee(['acme/website', '2 commits', 'acme/api', '1 commit']);
});

test('a commit opens with its details from GitHub', function () {
    GithubConnection::factory()->default()->create();
    $commit = FakeGitHub::commit('2026-06-10T09:00:00Z');
    new FakeGitHub([$commit]);

    $component = Livewire::test(Dashboard::class)->call('selectCommit', $commit['sha'], 'acme/website');

    $component->assertSee('header.blade.php')->assertSee('(15 total)')->assertSee('Jane Doe');
});

test('a share link can be created for a repository of the connection', function () {
    GithubConnection::factory()->default()->create(['name' => 'work']);
    new FakeGitHub;

    $component = Livewire::test(Dashboard::class)
        ->set('view', 'sharing')
        ->assertSee(['acme/api', 'acme/website'])
        ->set('newTokenRepository', 'acme/api')
        ->call('createToken');

    $component->assertSet('newTokenRepository', '');
    $this->assertDatabaseHas('share_tokens', ['connection' => 'work', 'repository' => 'acme/api']);
});

test('a connection is stored with an encrypted token once GitHub accepts it', function () {
    new FakeGitHub;

    Livewire::test(Dashboard::class)
        ->set('newConnName', 'work')
        ->set('newConnLabel', 'Work')
        ->set('newConnToken', 'ghp_secret')
        ->call('createConnection')
        ->assertHasNoErrors();

    expect(GithubConnection::sole())->name->toBe('work')->token->toBe('ghp_secret');
    $this->assertDatabaseMissing('github_connections', ['token' => 'ghp_secret']);
});

test('a connection is not stored when GitHub rejects the token', function () {
    new FakeGitHub(rejectsToken: true);

    Livewire::test(Dashboard::class)
        ->set('newConnName', 'work')
        ->set('newConnLabel', 'Work')
        ->set('newConnToken', 'ghp_wrong')
        ->call('createConnection')
        ->assertHasErrors('newConnToken');

    $this->assertDatabaseEmpty('github_connections');
});

test('a pause of more than 90 minutes starts a new work session', function (string $secondCommit, int $sessions, int $minutes) {
    GithubConnection::factory()->default()->create();
    new FakeGitHub([
        FakeGitHub::commit('2026-06-10T08:00:00Z', message: 'First'),
        FakeGitHub::commit($secondCommit, message: 'Second'),
    ]);

    $day = Livewire::test(Dashboard::class)->instance()->commitsByDate['2026-06-10'];

    expect($day['sessions'])->toHaveCount($sessions)
        ->and($day['total_minutes'])->toBe($minutes);
})->with([
    'an hour later' => ['2026-06-10T09:00:00Z', 1, 90],
    'exactly 90 minutes later' => ['2026-06-10T09:30:00Z', 1, 120],
    '91 minutes later' => ['2026-06-10T09:31:00Z', 2, 60],
    'in the afternoon' => ['2026-06-10T14:00:00Z', 2, 60],
    'part of a minute later' => ['2026-06-10T08:10:20Z', 1, 40],
]);

test('a rejected token shows a warning', function () {
    GithubConnection::factory()->default()->create(['name' => 'work']);
    new FakeGitHub(rejectsToken: true);

    $response = $this->withSession(['dashboard_authed' => true])->get('/');

    $response->assertOk()
        ->assertSee('Invalid GitHub credentials')
        ->assertSee('Update it on the Connections page.')
        ->assertDontSee('No commits found');
});

test('a token that is revoked later shows a warning as well', function () {
    GithubConnection::factory()->default()->create(['name' => 'work']);
    $github = new FakeGitHub([FakeGitHub::commit('2026-06-10T09:00:00Z')]);
    $component = Livewire::test(Dashboard::class)->assertSee('Fix the header');
    $github->rejectsToken = true;

    $component->set('from', '2026-06-01');

    $component->assertOk()->assertSee('Invalid GitHub credentials')->assertDontSee('No commits found');
});

test('the GitHub limit shows when to try again', function (string $url) {
    GithubConnection::factory()->default()->create(['name' => 'work']);
    $github = new FakeGitHub;
    $github->limitReached = true;

    $response = $this->withSession(['dashboard_authed' => true])->get($url);

    $response->assertOk()
        ->assertSee('GitHub limit reached')
        ->assertSee('in about 2 minutes')
        ->assertDontSee('Invalid GitHub credentials')
        ->assertDontSee('No commits found');
})->with([
    'timeline' => '/',
    'repositories' => '/?view=repositories',
    'share links' => '/share-links',
]);

test('the commits return once the limit is over', function () {
    GithubConnection::factory()->default()->create();
    $github = new FakeGitHub([FakeGitHub::commit('2026-06-10T09:00:00Z')]);
    $github->limitReached = true;
    $component = Livewire::test(Dashboard::class)->assertSee('GitHub limit reached');
    $github->limitReached = false;

    $component->call('$refresh');

    $component->assertSee('Fix the header')->assertDontSee('GitHub limit reached');
});

test('a commit that cannot be opened leaves the list in place', function () {
    GithubConnection::factory()->default()->create();
    $commit = FakeGitHub::commit('2026-06-10T09:00:00Z');
    $github = new FakeGitHub([$commit]);
    $component = Livewire::test(Dashboard::class)->assertSee('Fix the header');
    $github->limitReached = true;

    $component->call('selectCommit', $commit['sha'], 'acme/website');

    $component->assertSee('GitHub limit reached')->assertSee('Fix the header')->assertSet('selectedCommit', null);
});

test('the warning goes away on a connection that does work', function () {
    GithubConnection::factory()->default()->create(['name' => 'revoked']);
    GithubConnection::factory()->create(['name' => 'work']);
    $github = new FakeGitHub([FakeGitHub::commit('2026-06-10T09:00:00Z')], rejectsToken: true);
    $component = Livewire::test(Dashboard::class)->assertSee('Invalid GitHub credentials');
    $github->rejectsToken = false;

    $component->set('connection', 'work');

    $component->assertSee('Fix the header')->assertDontSee('Invalid GitHub credentials');
});

test('a secondary limit without an end time asks to try again in a minute', function (int $status) {
    GithubConnection::factory()->default()->create();
    $github = new FakeGitHub;
    $github->failure = [$status, 'You have exceeded a secondary rate limit.'];

    $response = $this->withSession(['dashboard_authed' => true])->get('/');

    $response->assertOk()->assertSee('in about 1 minute.')->assertDontSee('Invalid GitHub credentials');
})->with([403, 429]);

test('an outage of GitHub is still reported as an error', function () {
    GithubConnection::factory()->default()->create();
    $github = new FakeGitHub([FakeGitHub::commit('2026-06-10T09:00:00Z')]);
    $this->withSession(['dashboard_authed' => true])->get('/')->assertOk();
    $github->failure = [503, 'Service unavailable'];

    $response = $this->withSession(['dashboard_authed' => true])->get('/?from=2026-06-01');

    $response->assertServerError();
});
