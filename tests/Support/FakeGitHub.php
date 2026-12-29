<?php

namespace Tests\Support;

use GrahamCampbell\GitHub\HttpClient\BuilderFactory;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * Answers the requests of the GitHub client without the network. Everything between Dashboard and the HTTP client
 * stays real: the bridge, the API client and the HTTP cache.
 */
class FakeGitHub
{
    /** @var list<string> */
    public array $requests = [];

    /** @var list<string> */
    public array $searches = [];

    /** The number of times the client asked whether its cached response was still current, and it was. */
    public int $notModified = 0;

    /** Answer every request as GitHub does once the limit is reached. */
    public bool $limitReached = false;

    /**
     * Answer every request with this status and message.
     *
     * @var array{int, string}|null
     */
    public ?array $failure = null;

    private string $ifNoneMatch = '';

    /**
     * @param  list<array<string, mixed>>  $commits
     */
    public function __construct(public array $commits = [], public bool $rejectsToken = false)
    {
        $psrFactory = new HttpFactory;

        app()->instance('github.httpclientfactory', new BuilderFactory(
            new Client(['handler' => $this->respond(...)]),
            $psrFactory,
            $psrFactory,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public static function commit(string $date, string $repository = 'acme/website', string $message = 'Fix the header'): array
    {
        $sha = sha1($date.$repository.$message);

        return [
            'sha' => $sha,
            'html_url' => "https://github.com/{$repository}/commit/{$sha}",
            'commit' => ['message' => $message, 'author' => ['name' => 'Jane Doe', 'date' => $date]],
            'repository' => ['full_name' => $repository, 'html_url' => "https://github.com/{$repository}"],
        ];
    }

    private function respond(RequestInterface $request): PromiseInterface
    {
        $path = $request->getUri()->getPath();
        parse_str($request->getUri()->getQuery(), $query);
        $this->requests[] = $path;
        $this->ifNoneMatch = $request->getHeaderLine('If-None-Match');

        if ($this->rejectsToken) {
            return $this->json(['message' => 'Bad credentials'], 401);
        }

        if ($this->failure) {
            return $this->json(['message' => $this->failure[1]], $this->failure[0]);
        }

        if ($this->limitReached) {
            return Create::promiseFor(new Response(403, [
                'Content-Type' => 'application/json',
                'X-RateLimit-Limit' => '30',
                'X-RateLimit-Remaining' => '0',
                'X-RateLimit-Reset' => (string) now()->addSeconds(80)->timestamp,
            ], json_encode(['message' => 'API rate limit exceeded for user ID 1.'])));
        }

        if ($path === '/user') {
            return $this->json(['login' => 'jane']);
        }

        if ($path === '/user/repos') {
            return $this->json([['full_name' => 'acme/website'], ['full_name' => 'acme/api']]);
        }

        if ($path === '/search/commits') {
            $this->searches[] = $query['q'];
            preg_match('/ repo:(\S+)/', $query['q'], $repository);

            $commits = array_values(array_filter(
                $this->commits,
                fn (array $commit): bool => ! $repository || $commit['repository']['full_name'] === $repository[1],
            ));

            return $this->json(['total_count' => count($commits), 'items' => $commits]);
        }

        foreach ($this->commits as $commit) {
            if ($path === "/repos/{$commit['repository']['full_name']}/commits/{$commit['sha']}") {
                unset($commit['repository']);

                return $this->json($commit + [
                    'stats' => ['additions' => 12, 'deletions' => 3, 'total' => 15],
                    'files' => [['filename' => 'header.blade.php', 'status' => 'modified', 'additions' => 12, 'deletions' => 3]],
                ]);
            }
        }

        return $this->json(['message' => "No fake for {$path}"], 404);
    }

    /**
     * @param  array<mixed>  $data
     */
    private function json(array $data, int $status = 200): PromiseInterface
    {
        $etag = '"'.md5(serialize($data)).'"';

        if ($status === 200 && $etag === $this->ifNoneMatch) {
            $this->notModified++;

            return Create::promiseFor(new Response(304, ['ETag' => $etag]));
        }

        return Create::promiseFor(new Response($status, ['Content-Type' => 'application/json', 'ETag' => $etag], json_encode($data)));
    }
}
