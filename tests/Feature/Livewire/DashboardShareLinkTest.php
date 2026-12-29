<?php

use App\Livewire\Dashboard;
use App\Models\GithubConnection;
use App\Models\ShareToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Attributes\Computed;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\FakeGitHub;

uses(RefreshDatabase::class);

/** Everything a visitor of a share link must not be able to do, with arguments that would work for the owner. */
const OWNER_ACTIONS = [
    'createToken' => [],
    'deleteToken' => [1],
    'createConnection' => [],
    'editConnection' => [1],
    'cancelEditConnection' => [],
    'saveConnection' => [],
    'setDefaultConnection' => [2],
    'deleteConnection' => [1],
    'clearCache' => [],
];

/** What a visitor may call. */
const VISITOR_ACTIONS = ['selectCommit', 'closeCommit'];

beforeEach(function () {
    $this->travelTo('2026-06-15 12:00:00');
});

function openShareLink(?string $repository = 'acme/website'): Testable
{
    GithubConnection::factory()->default()->create(['name' => 'work', 'label' => 'Work']);
    GithubConnection::factory()->create(['name' => 'other', 'label' => 'Other client']);
    $share = ShareToken::factory()->create(['connection' => 'work', 'repository' => $repository]);

    return Livewire::test(Dashboard::class, ['shareTokenId' => $share->id]);
}

test('a visitor is refused every action of the owner', function (string $action, array $arguments) {
    new FakeGitHub;
    $component = openShareLink()
        ->set('newTokenConnection', 'work')
        ->set('newConnName', 'new')
        ->set('newConnLabel', 'New')
        ->set('newConnToken', 'ghp_new')
        ->set('editConnId', 1)
        ->set('editConnLabel', 'Changed');

    $component->call($action, ...$arguments)->assertForbidden();

    expect(ShareToken::count())->toBe(1)
        ->and(GithubConnection::orderBy('id')->pluck('label', 'name')->all())->toBe(['work' => 'Work', 'other' => 'Other client'])
        ->and(GithubConnection::where('is_default', true)->value('name'))->toBe('work');
})->with(array_map(fn (string $action): array => [$action, OWNER_ACTIONS[$action]], array_keys(OWNER_ACTIONS)));

test('every action of the dashboard is either for visitors or refused to them', function () {
    $actions = collect((new ReflectionClass(Dashboard::class))->getMethods(ReflectionMethod::IS_PUBLIC))
        ->filter(fn (ReflectionMethod $method): bool => $method->class === Dashboard::class && ! $method->getAttributes(Computed::class))
        ->map->getName()
        ->reject(fn (string $name): bool => str($name)->is(['mount', 'hydrate', 'updated*', 'render']));

    expect($actions->sort()->values()->all())
        ->toBe(collect([...array_keys(OWNER_ACTIONS), ...VISITOR_ACTIONS])->sort()->values()->all());
});

test('a visitor cannot take the lock off', function (string $property) {
    new FakeGitHub;

    openShareLink()->set($property, null);
})->with(['shareTokenId', 'lockedConnection', 'lockedRepository'])->throws(CannotUpdateLockedPropertyException::class);

test('a visitor cannot switch to another connection', function () {
    new FakeGitHub;

    openShareLink()->set('connection', 'other')->assertSet('connection', 'work');
});

test('the URL of a share link cannot name another connection', function () {
    $github = new FakeGitHub([FakeGitHub::commit('2026-06-10T09:00:00Z')]);
    openShareLink();

    $response = $this->get(route('share', ShareToken::sole()->token).'?connection=other&from=2026-06-01+repo:acme/api');

    $response->assertOk()->assertSee('Shared view · work')->assertDontSee('other');
    expect($github->searches)->toHaveCount(1);
});

test('a visitor sees the limit warning when the list cannot be checked', function () {
    $commit = FakeGitHub::commit('2026-06-10T09:00:00Z');
    $github = new FakeGitHub([$commit]);
    $component = openShareLink();
    $this->travel(61)->minutes();
    $github->limitReached = true;

    $component->call('selectCommit', $commit['sha'], 'acme/website')->assertOk()->assertSee('GitHub limit reached');
});

test('the pages of the owner do not open through the URL of a share link', function (string $view) {
    new FakeGitHub;
    openShareLink();

    $response = $this->get(route('share', ShareToken::sole()->token)."?view={$view}");

    $response->assertOk()->assertSee('Commits')->assertDontSee('Other client')->assertDontSee('Generate link');
})->with(['sharing', 'connections']);

test('the pages of the owner do not open by changing the view', function (string $view) {
    new FakeGitHub;

    openShareLink()->set('view', $view)
        ->assertSet('view', 'timeline')
        ->assertDontSee('Other client')
        ->assertDontSee('Generate link');
})->with(['sharing', 'connections']);

test('a date cannot add a repository to the search', function (string $property) {
    $github = new FakeGitHub;

    openShareLink()->set($property, '2026-06-14 repo:acme/api')->assertOk();

    expect(implode(' ', $github->searches))->not->toContain('acme/api');
})->with(['from', 'to']);

test('a visitor opens a commit of the shared repository', function () {
    $commit = FakeGitHub::commit('2026-06-10T09:00:00Z');
    new FakeGitHub([$commit]);

    openShareLink()->call('selectCommit', $commit['sha'], 'acme/website')->assertSee('header.blade.php');
});

test('a visitor cannot open a commit that is not in the list', function (?string $shared) {
    $listed = FakeGitHub::commit('2026-06-10T09:00:00Z');
    $older = FakeGitHub::commit('2025-01-10T09:00:00Z', 'acme/api', 'Secret');
    $github = new FakeGitHub([$listed]);
    $component = openShareLink($shared);
    $github->commits[] = $older;

    $component->call('selectCommit', $older['sha'], 'acme/api')->assertForbidden();
})->with(['link to a repository' => 'acme/website', 'link to a connection' => null]);

test('an open share page stops working once the link is revoked', function () {
    new FakeGitHub;
    $component = openShareLink();
    ShareToken::query()->delete();

    $component->call('$refresh')->assertNotFound();
});
