<?php

namespace App\Livewire;

use App\Models\GithubConnection;
use App\Models\ShareToken;
use Carbon\Carbon;
use Github\Exception\ApiLimitExceedException;
use Github\Exception\RuntimeException;
use Github\ResultPager;
use GrahamCampbell\GitHub\Facades\GitHub;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('components.layouts.app')]
class Dashboard extends Component
{
    /** Minutes gap between commits that starts a new work session. */
    private const SESSION_GAP_MINUTES = 90;

    /** Extra minutes added per session for work done before the first commit. */
    private const SESSION_PADDING_MINUTES = 30;

    #[Url(as: 'connection', except: '')]
    public string $connection = '';

    /** Name of the connection whose credentials were rejected by GitHub (null = no error). */
    public ?string $credentialError = null;

    #[Url(as: 'from', except: '')]
    public string $from = '';

    #[Url(as: 'to', except: '')]
    public string $to = '';

    #[Url(as: 'view', except: 'timeline')]
    public string $view = 'timeline';

    public string $preset = '';

    /** When set, the page is opened through this share link, by a visitor without a password. */
    #[Locked]
    public ?int $shareTokenId = null;

    /** When set, the user can only view this connection (share link mode). */
    #[Locked]
    public ?string $lockedConnection = null;

    /** When set, only commits for this repository are shown (share link mode). */
    #[Locked]
    public ?string $lockedRepository = null;

    /** New token form fields */
    public string $newTokenLabel = '';

    public string $newTokenConnection = '';

    public string $newTokenRepository = '';

    /** New connection form fields */
    public string $newConnName = '';

    public string $newConnLabel = '';

    public string $newConnToken = '';

    /** Edit connection fields */
    public ?int $editConnId = null;

    public string $editConnLabel = '';

    public string $editConnToken = '';

    /** Currently selected commit detail (null = modal closed). */
    public ?array $selectedCommit = null;

    /** Minutes until GitHub accepts requests again (null = no limit reached). */
    protected ?int $retryInMinutes = null;

    public function hydrate(): void
    {
        // A page that is still open must not outlive its share link.
        abort_if($this->lockedConnection !== null && ! ShareToken::whereKey($this->shareTokenId)->exists(), 404);

        // Every request asks GitHub again, so a warning of the previous one no longer counts.
        $this->credentialError = null;
    }

    public function mount(?int $shareTokenId = null): void
    {
        // Set view based on route
        $routeName = request()->route()?->getName();
        if ($routeName === 'share-links') {
            $this->view = 'sharing';
        } elseif ($routeName === 'connections') {
            $this->view = 'connections';
        }

        // Don't set date/connection defaults on pages that don't need them —
        // leaving them as '' (the #[Url] except value) keeps the URL clean.
        $isDataPage = ! in_array($routeName, ['share-links', 'connections']);

        if ($shareTokenId !== null) {
            $shareToken = ShareToken::findOrFail($shareTokenId);
            $this->shareTokenId = $shareToken->id;
            $this->lockedConnection = $shareToken->connection;
            $this->lockedRepository = $shareToken->repository;
            $this->connection = $shareToken->connection;
        } else {
            // Default to the marked default connection, falling back to first alphabetically
            $default = GithubConnection::where('is_default', true)->value('name')
                ?? GithubConnection::orderBy('name')->value('name');
            if ($default) {
                if ($isDataPage && ! $this->connection) {
                    $this->connection = $default;
                }
                $this->newTokenConnection = $this->connection ?: $default;
            } elseif ($isDataPage) {
                // No connections yet — land on the Connections tab
                $this->view = 'connections';
            }
        }

        if ($isDataPage) {
            if (! $this->from) {
                $this->from = now()->subDays(30)->toDateString();
            }
            if (! $this->to) {
                $this->to = now()->toDateString();
            }
        }
    }

    /** When a preset is chosen, calculate and apply the corresponding date range. */
    public function updatedPreset(string $value): void
    {
        if (! $value) {
            return;
        }

        [$this->from, $this->to] = $this->calculatePresetDates($value);
    }

    /** Clear the preset label when the user manually edits the start date. */
    public function updatedFrom(): void
    {
        $this->preset = '';
    }

    /** Clear the preset label when the user manually edits the end date. */
    public function updatedTo(): void
    {
        $this->preset = '';
    }

    /** Prevent changing connection when in share/locked mode. */
    public function updatedConnection(): void
    {
        if ($this->lockedConnection !== null) {
            $this->connection = $this->lockedConnection;
        }
    }

    /** Bust repo list cache when the share form connection changes. */
    public function updatedNewTokenConnection(): void
    {
        unset($this->newTokenRepositories);
        $this->newTokenRepository = '';
    }

    /** Generate a new share token. */
    public function createToken(): void
    {
        $this->denyVisitors();

        ShareToken::create([
            'token' => Str::random(32),
            'connection' => $this->newTokenConnection,
            'repository' => $this->newTokenRepository ?: null,
            'label' => $this->newTokenLabel ?: null,
        ]);

        $this->newTokenLabel = '';
        $this->newTokenRepository = '';
        unset($this->shareTokens); // bust computed cache
    }

    /** Delete a share token by id. */
    public function deleteToken(int $id): void
    {
        $this->denyVisitors();

        ShareToken::destroy($id);
        unset($this->shareTokens);
    }

    #[Computed]
    public function newTokenRepositories(): Collection
    {
        if (! $this->newTokenConnection) {
            return collect();
        }

        $this->bootGitHubConnection($this->newTokenConnection);
        $client = GitHub::connection($this->newTokenConnection);
        $pager = new ResultPager($client);

        $cacheKey = 'repos:'.$this->newTokenConnection;

        try {
            return Cache::remember($cacheKey, now()->addHour(), function () use ($pager, $client) {
                return collect($pager->fetchAll($client->api('me'), 'repositories', ['all', 'full_name', 'asc']))
                    ->pluck('full_name')
                    ->sort()
                    ->values();
            });
        } catch (RuntimeException $exception) {
            $this->warnAbout($exception, $this->newTokenConnection, rethrowOther: true);

            return collect();
        }
    }

    #[Computed]
    public function shareTokens(): Collection
    {
        return ShareToken::orderByDesc('created_at')->get();
    }

    #[Computed]
    public function connections(): Collection
    {
        return GithubConnection::orderBy('label')->get();
    }

    /** Create a new GitHub connection. */
    public function createConnection(): void
    {
        $this->denyVisitors();

        $this->validate([
            'newConnName' => 'required|alpha_dash|unique:github_connections,name',
            'newConnLabel' => 'required|string|max:100',
            'newConnToken' => 'required|string',
        ]);

        if (! $this->validateGitHubToken($this->newConnToken)) {
            $this->addError('newConnToken', 'GitHub rejected this token. Please check it and try again.');

            return;
        }

        GithubConnection::create([
            'name' => $this->newConnName,
            'label' => $this->newConnLabel,
            'token' => $this->newConnToken,
        ]);

        $this->newConnName = $this->newConnLabel = $this->newConnToken = '';
        $this->credentialError = null;
        unset($this->connections);
    }

    /** Start editing a connection (populate edit fields). */
    public function editConnection(int $id): void
    {
        $this->denyVisitors();

        $conn = GithubConnection::findOrFail($id);
        $this->editConnId = $id;
        $this->editConnLabel = $conn->label;
        $this->editConnToken = ''; // never pre-fill the token
    }

    /** Cancel inline edit. */
    public function cancelEditConnection(): void
    {
        $this->denyVisitors();

        $this->editConnId = null;
        $this->editConnLabel = $this->editConnToken = '';
    }

    /** Persist label (and optionally token) changes for a connection. */
    public function saveConnection(): void
    {
        $this->denyVisitors();

        $this->validate([
            'editConnLabel' => 'required|string|max:100',
            'editConnToken' => 'nullable|string',
        ]);

        if ($this->editConnToken !== '' && ! $this->validateGitHubToken($this->editConnToken)) {
            $this->addError('editConnToken', 'GitHub rejected this token. Please check it and try again.');

            return;
        }

        $conn = GithubConnection::findOrFail($this->editConnId);
        $conn->label = $this->editConnLabel;
        if ($this->editConnToken !== '') {
            $conn->token = $this->editConnToken;
        }
        $conn->save();

        $this->editConnId = null;
        $this->editConnLabel = $this->editConnToken = '';
        $this->credentialError = null;
        unset($this->connections);
    }

    /** Mark a connection as the default (clears the flag on all others). */
    public function setDefaultConnection(int $id): void
    {
        $this->denyVisitors();

        GithubConnection::where('id', '!=', $id)->update(['is_default' => false]);
        GithubConnection::where('id', $id)->update(['is_default' => true]);
        unset($this->connections);
    }

    /** Delete a GitHub connection by id. */
    public function deleteConnection(int $id): void
    {
        $this->denyVisitors();

        $wasDefault = GithubConnection::where('id', $id)->value('is_default');

        GithubConnection::destroy($id);
        unset($this->connections);

        // If the deleted connection was the default, assign the flag to the next one
        if ($wasDefault) {
            $next = GithubConnection::orderBy('name')->first();
            $next?->update(['is_default' => true]);
        }

        // Reset to the default (or first remaining) connection
        $default = GithubConnection::where('is_default', true)->value('name')
            ?? GithubConnection::orderBy('name')->value('name');
        $this->connection = $default ?? '';
        $this->newTokenConnection = $this->connection;
    }

    /** Open the commit detail modal by fetching full details from GitHub. */
    public function selectCommit(string $sha, string $repo): void
    {
        // The token can read more than the link shares, so a visitor only opens what is in the list.
        if ($this->lockedConnection !== null) {
            $isListed = $this->items->contains(
                fn (array $item): bool => $item['sha'] === $sha && $item['repository']['full_name'] === $repo,
            );

            if ($this->retryInMinutes || $this->credentialError) {
                return;
            }

            abort_unless($isListed, 403);
        }

        $this->bootGitHubConnection($this->connection);
        $client = GitHub::connection($this->connection);

        [$owner, $repoName] = explode('/', $repo, 2);

        try {
            $commit = $client->api('repo')->commits()->show($owner, $repoName, $sha);
        } catch (RuntimeException $exception) {
            $this->warnAbout($exception, $this->connection);

            return;
        }

        // The full commit API response omits repository info, so we inject it.
        $commit['repository'] = [
            'full_name' => $repo,
            'html_url' => 'https://github.com/'.$repo,
        ];

        $this->selectedCommit = $commit;
    }

    /** Close the commit detail modal. */
    public function closeCommit(): void
    {
        $this->selectedCommit = null;
    }

    public function clearCache(): void
    {
        $this->denyVisitors();

        Cache::flush();
        unset($this->username, $this->items, $this->newTokenRepositories);
    }

    #[Computed]
    public function username(): string
    {
        if (! $this->connection) {
            return '';
        }

        $this->bootGitHubConnection($this->connection);

        try {
            return Cache::remember('username:'.$this->connection, now()->addHour(), function () {
                return GitHub::connection($this->connection)->currentUser()->show()['login'];
            });
        } catch (RuntimeException $exception) {
            $this->warnAbout($exception, $this->connection);

            return '';
        }
    }

    #[Computed]
    public function items(): Collection
    {
        // Both dates end up in the search query, where anything else could widen the search.
        if (! $this->connection || ! $this->isDate($this->from) || ! $this->isDate($this->to) || ! $this->username) {
            return collect();
        }

        $this->bootGitHubConnection($this->connection);
        $client = GitHub::connection($this->connection);
        $pager = new ResultPager($client);

        $query = "author:{$this->username} author-date:{$this->from}..{$this->to}";
        if ($this->lockedRepository) {
            $query .= " repo:{$this->lockedRepository}";
        }

        $cacheKey = 'commits:'.$this->connection.':'.md5($query);

        try {
            return Cache::remember($cacheKey, now()->addHour(), function () use ($pager, $client, $query) {
                return collect($pager->fetchAll($client->api('search'), 'commits', [
                    $query,
                    'author-date',
                    'desc',
                ]));
            });
        } catch (RuntimeException $exception) {
            $this->warnAbout($exception, $this->connection, rethrowOther: true);

            return collect();
        }
    }

    #[Computed]
    public function commitsByDate(): Collection
    {
        return $this->items
            ->groupBy(fn (array $item) => substr($item['commit']['author']['date'], 0, 10))
            ->sortKeysDesc()
            ->map(fn (Collection $dayCommits) => $this->buildDayData($dayCommits));
    }

    #[Computed]
    public function totalCommits(): int
    {
        return $this->items->count();
    }

    #[Computed]
    public function totalRepos(): int
    {
        return $this->items->pluck('repository.full_name')->unique()->count();
    }

    #[Computed]
    public function totalMinutes(): int
    {
        return $this->commitsByDate->sum('total_minutes');
    }

    #[Computed]
    public function timeByRepo(): Collection
    {
        return collect($this->commitsByDate)
            ->flatMap(fn (array $dayData) => $dayData['sessions'])
            ->groupBy(fn (array $session) => $session['commits']->first()['repository']['full_name'])
            ->map(fn (Collection $sessions, string $repoName) => [
                'full_name' => $repoName,
                'html_url' => $sessions->first()['commits']->first()['repository']['html_url'],
                'minutes' => $sessions->sum('minutes'),
                'commit_count' => $sessions->sum(fn (array $s) => $s['commits']->count()),
                'session_count' => $sessions->count(),
                'commits' => $sessions
                    ->flatMap(fn (array $s) => $s['commits'])
                    ->sortByDesc(fn (array $c) => $c['commit']['author']['date'])
                    ->values(),
            ])
            ->sortByDesc('minutes')
            ->values();
    }

    public function render(): View
    {
        if ($this->lockedConnection !== null && ! in_array($this->view, ['timeline', 'repositories'])) {
            $this->view = 'timeline';
        }

        $needsData = in_array($this->view, ['timeline', 'repositories']);

        // Everything that asks GitHub runs before the view, which shows the warnings at the top.
        $newTokenRepositories = $this->view === 'sharing' ? $this->newTokenRepositories : collect();
        $totalCommits = $needsData ? $this->totalCommits : 0;

        return view('livewire.dashboard', [
            'newTokenRepositories' => $newTokenRepositories,
            'retryInMinutes' => $this->retryInMinutes,
            'loadFailed' => $totalCommits === 0 && ($this->credentialError || $this->retryInMinutes),
            'commitsByDate' => $needsData ? $this->commitsByDate : collect(),
            'timeByRepo' => $needsData ? $this->timeByRepo : collect(),
            'totalCommits' => $totalCommits,
            'totalRepos' => $needsData ? $this->totalRepos : 0,
            'totalMinutes' => $needsData ? $this->totalMinutes : 0,
            'connections' => $this->connections,
            'shareTokens' => $this->lockedConnection === null ? $this->shareTokens : collect(),
        ]);
    }

    /** Refuse an action of the owner on a share link: every public method can be called from the browser. */
    private function denyVisitors(): void
    {
        abort_if($this->lockedConnection !== null, 403);
    }

    private function isDate(string $value): bool
    {
        return preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) === 1;
    }

    /** Show a warning for a reached limit or a rejected token, instead of an error page. */
    private function warnAbout(RuntimeException $exception, string $connection, bool $rethrowOther = false): void
    {
        // The client only recognises a secondary limit when GitHub sends the time it ends.
        $limitReached = $exception instanceof ApiLimitExceedException
            || $exception->getCode() === 429
            || str_contains($exception->getMessage(), 'rate limit');

        if ($limitReached) {
            $reset = $exception instanceof ApiLimitExceedException ? $exception->getResetTime() : 0;
            $this->retryInMinutes = max(1, (int) ceil(($reset - now()->timestamp) / 60));

            return;
        }

        if ($rethrowOther && ! in_array($exception->getCode(), [401, 403])) {
            throw $exception;
        }

        $this->credentialError = $connection;
    }

    /** Test a raw token against the GitHub API. Returns false if credentials are rejected. */
    private function validateGitHubToken(string $token): bool
    {
        $tempName = '_validate_'.uniqid();

        config(['github.connections.'.$tempName => [
            'method' => 'token',
            'token' => $token,
        ]]);

        try {
            GitHub::connection($tempName)->currentUser()->show();

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    /** Configure the Graham-Campbell GitHub manager from DB at runtime. */
    private function bootGitHubConnection(string $name): void
    {
        if (! $name) {
            return;
        }

        $token = GithubConnection::where('name', $name)->value('token');

        config(['github.connections.'.$name => [
            'method' => 'token',
            'token' => $token,
            'cache' => 'main',
        ]]);
    }

    /**
     * Groups a day's commits into work sessions and estimates time for each.
     *
     * @return array{total_minutes: int, sessions: list<array{minutes: int, commits: Collection}>}
     */
    private function buildDayData(Collection $commits): array
    {
        $sorted = $commits
            ->sortBy(fn (array $c) => $c['commit']['author']['date'])
            ->values();

        // Split into sessions on time gap OR repository change
        $sessions = [];
        $current = [];
        $prevTime = null;
        $prevRepo = null;

        foreach ($sorted as $commit) {
            $time = Carbon::parse($commit['commit']['author']['date']);
            $repo = $commit['repository']['full_name'];

            $timeGapExceeded = $prevTime !== null && $prevTime->diffInMinutes($time) > self::SESSION_GAP_MINUTES;
            $repoChanged = $prevRepo !== null && $repo !== $prevRepo;

            if ($timeGapExceeded || $repoChanged) {
                $sessions[] = $current;
                $current = [];
            }

            $current[] = $commit;
            $prevTime = $time;
            $prevRepo = $repo;
        }

        if (! empty($current)) {
            $sessions[] = $current;
        }

        // Calculate estimated minutes per session and reverse for newest-first display
        $totalMinutes = 0;
        $sessionsData = [];

        foreach (array_reverse($sessions) as $sessionCommits) {
            $first = Carbon::parse($sessionCommits[0]['commit']['author']['date']);
            $last = Carbon::parse(end($sessionCommits)['commit']['author']['date']);
            $minutes = (int) round($first->diffInMinutes($last)) + self::SESSION_PADDING_MINUTES;
            $totalMinutes += $minutes;

            $sessionsData[] = [
                'minutes' => $minutes,
                'commits' => collect(array_reverse($sessionCommits)),
            ];
        }

        return [
            'total_minutes' => $totalMinutes,
            'sessions' => $sessionsData,
        ];
    }

    /** Calculate from/to date strings for a named preset. Returns [from, to]. */
    private function calculatePresetDates(string $preset): array
    {
        $today = now()->startOfDay();

        return match ($preset) {
            'this_week' => [
                $today->clone()->startOfWeek(Carbon::MONDAY)->toDateString(),
                $today->toDateString(),
            ],
            'last_week' => [
                $today->clone()->subWeek()->startOfWeek(Carbon::MONDAY)->toDateString(),
                $today->clone()->subWeek()->endOfWeek(Carbon::SUNDAY)->toDateString(),
            ],
            'this_month' => [
                $today->clone()->startOfMonth()->toDateString(),
                $today->toDateString(),
            ],
            'last_month' => [
                $today->clone()->subMonthNoOverflow()->startOfMonth()->toDateString(),
                $today->clone()->subMonthNoOverflow()->endOfMonth()->toDateString(),
            ],
            'last_7' => [$today->clone()->subDays(6)->toDateString(), $today->toDateString()],
            'last_30' => [$today->clone()->subDays(29)->toDateString(), $today->toDateString()],
            'last_90' => [$today->clone()->subDays(89)->toDateString(), $today->toDateString()],
            'this_year' => [
                $today->clone()->startOfYear()->toDateString(),
                $today->toDateString(),
            ],
            'last_year' => [
                $today->clone()->subYear()->startOfYear()->toDateString(),
                $today->clone()->subYear()->endOfYear()->toDateString(),
            ],
            'this_quarter' => [
                $today->clone()->startOfQuarter()->toDateString(),
                $today->toDateString(),
            ],
            'last_quarter' => [
                $today->clone()->subQuarter()->startOfQuarter()->toDateString(),
                $today->clone()->subQuarter()->endOfQuarter()->toDateString(),
            ],
            default => [$this->from, $this->to],
        };
    }
}
