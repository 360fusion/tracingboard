<?php

namespace App\Services\StaticSite;

use App\Models\SiteDeploy;
use App\Models\SiteDeployTarget;
use App\Models\SiteRelease;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Sends a built release of a club's website to one of its targets, recording the outcome on the SiteDeploy row.
 * Only changed files travel: the release's manifest is compared with the one sent last time, which is stored with the
 * files. Pages go last, so a visitor never gets a new page before the CSS and images it needs. Only files a previous
 * push sent are ever deleted, so anything else on the server or in the repository is left alone. Every push also sends
 * VERSION_FILE, which CheckStaticSiteLive reads back from the destination's public address to see the version is live.
 */
class SiteDeployer
{
    public const VERSION_FILE = '.well-known/tracingboard-version.txt';

    public function __construct(private FtpConnection $ftp, private SftpConnection $sftp, private CpanelConnection $cpanel) {}

    public function run(SiteDeploy $deploy): void
    {
        $deploy->update(['status' => 'running']);

        try {
            $release = $deploy->release;
            $target = $deploy->target;

            if (! $release || $release->status !== 'ready' || ! is_dir($release->path()) || ! $target) {
                throw new StaticSiteException('That version of the website or the destination no longer exists.');
            }

            [$sent, $deleted, $message] = $target->type === 'github'
                ? $this->toGitHub($release, $target)
                : $this->toFiles($release, $target);

            $deploy->update(['status' => 'done', 'files_sent' => $sent, 'files_deleted' => $deleted, 'message' => $message]);
        } catch (Throwable $e) {
            if (! $e instanceof StaticSiteException) {
                report($e);
            }
            $deploy->update(['status' => 'failed', 'message' => mb_substr($e instanceof StaticSiteException ? $e->getMessage() : 'The push failed: '.$e->getMessage(), 0, 1000)]);
        }
    }

    /**
     * @return array{0: int, 1: int, 2: string}
     */
    private function toFiles(SiteRelease $release, SiteDeployTarget $target): array
    {
        $config = $target->config;
        $root = '/'.trim((string) ($config['path'] ?? ''), '/');
        $root = $root === '/' ? '' : $root;
        $files = $this->connect($target);

        try {
            $local = StaticSiteBuilder::manifest($release);
            $remote = json_decode((string) $files->get($root.'/'.StaticSiteBuilder::MANIFEST), true) ?: [];
            [$changed, $removed] = $this->diff($local, is_array($remote) ? $remote : []);

            foreach ($changed as $path) {
                $files->put($root.'/'.$path, $release->path().'/'.$path);
            }
            foreach ($removed as $path) {
                $files->delete($root.'/'.$path);
            }
            $version = (string) tempnam(sys_get_temp_dir(), 'site-version');
            file_put_contents($version, self::versionFile($release));
            try {
                $files->put($root.'/'.self::VERSION_FILE, $version);
            } finally {
                @unlink($version);
            }
            // Last, so an interrupted push is simply redone next time.
            $files->put($root.'/'.StaticSiteBuilder::MANIFEST, $release->path().'/'.StaticSiteBuilder::MANIFEST);
        } finally {
            $files->close();
        }

        return [count($changed), count($removed), $changed === [] && $removed === [] ? 'Already up to date.' : 'Website updated.'];
    }

    private function connect(SiteDeployTarget $target): RemoteFiles
    {
        $config = $target->config;

        return match ($target->type) {
            'sftp' => tap($this->sftp, function (SftpConnection $sftp) use ($target, $config) {
                $fingerprint = $sftp->connect((string) $config['host'], (int) ($config['port'] ?? 22), (string) $config['username'], (string) $config['password'], $config['host_key'] ?? null);

                // Trusted from the first push on (the lodge chose this server); every later push must see the same key.
                if (empty($config['host_key'])) {
                    $target->update(['config' => [...$config, 'host_key' => $fingerprint]]);
                }
            }),
            'cpanel' => tap($this->cpanel, fn (CpanelConnection $cpanel) => $cpanel->connect((string) $config['host'], (int) ($config['port'] ?? 2083), (string) $config['username'], (string) $config['token'])),
            default => tap($this->ftp, fn (FtpConnection $ftp) => $ftp->connect((string) $config['host'], (int) ($config['port'] ?? 21), empty($config['insecure']), (string) $config['username'], (string) $config['password'])),
        };
    }

    /**
     * One commit with the changed files on the chosen branch, through GitHub's Git Data API.
     *
     * @return array{0: int, 1: int, 2: string}
     */
    private function toGitHub(SiteRelease $release, SiteDeployTarget $target): array
    {
        $config = $target->config;
        $branch = (string) ($config['branch'] ?? 'main');
        $api = $this->githubApi($target);

        $head = $this->github($api->get('git/ref/heads/'.rawurlencode($branch)), [404, 409]);

        if (! $head) {
            // A brand-new repository has no commits, and Git's API can't add to it until it has one.
            $this->github($api->put('contents/README.md', ['message' => 'Start the website repository', 'branch' => $branch, 'content' => base64_encode("Website published by Tracing Board.\n")]));
            $head = $this->github($api->get('git/ref/heads/'.rawurlencode($branch)));
        }

        $headSha = $head['object']['sha'];
        $baseTree = $this->github($api->get('git/commits/'.$headSha))['tree']['sha'];

        $remoteManifest = $this->github($api->get('contents/'.StaticSiteBuilder::MANIFEST, ['ref' => $branch]), [404]);
        $remote = $remoteManifest ? (json_decode((string) base64_decode((string) $remoteManifest['content']), true) ?: []) : [];

        // Files made for this repository rather than taken from the release (the cPanel deploy instructions).
        $extra = [self::VERSION_FILE => self::versionFile($release)];
        if (filled($config['cpanel_path'] ?? null)) {
            $extra['.cpanel.yml'] = self::cpanelYaml((string) $config['cpanel_path']);
        }
        // GitHub Pages serves the repository on the lodge's own domain only while this file names it.
        if (! empty($config['pages']) && ($domain = self::customDomain($target))) {
            $extra['CNAME'] = $domain."\n";
        }

        $local = StaticSiteBuilder::manifest($release);
        unset($local[StaticSiteBuilder::MANIFEST]);
        $local += array_map('sha1', $extra);
        ksort($local);
        [$changed, $removed] = $this->diff($local, $remote);

        if ($changed === [] && $removed === []) {
            return [0, 0, 'Already up to date.'];
        }

        $contents = fn (string $path) => $extra[$path] ?? (string) file_get_contents($release->path().'/'.$path);
        $files = [...array_map(fn (string $path) => [$path, $contents($path)], $changed), [StaticSiteBuilder::MANIFEST, (string) json_encode($local, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)]];

        $tree = [];
        foreach ($files as [$path, $content]) {
            $blob = $this->github($api->post('git/blobs', ['content' => base64_encode($content), 'encoding' => 'base64']));
            $tree[] = ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'sha' => $blob['sha']];
        }
        foreach ($removed as $path) {
            $tree[] = ['path' => $path, 'mode' => '100644', 'type' => 'blob', 'sha' => null];
        }

        $newTree = $this->github($api->post('git/trees', ['base_tree' => $baseTree, 'tree' => $tree]));
        $commit = $this->github($api->post('git/commits', [
            'message' => 'Publish website version '.$release->id,
            'tree' => $newTree['sha'],
            'parents' => [$headSha],
        ]));
        $this->github($api->patch('git/refs/heads/'.rawurlencode($branch), ['sha' => $commit['sha']]));

        return [count($changed), count($removed), 'Committed '.substr((string) $commit['sha'], 0, 7).' to '.$branch.'.'];
    }

    /**
     * Turns on GitHub Pages for the destination's repository and branch (or updates it), with the lodge's own domain if
     * it has one, and remembers what GitHub says about it. Safe to repeat: it is also how the status is refreshed.
     *
     * @return array{status: ?string, url: ?string}
     */
    public function githubPages(SiteDeployTarget $target): array
    {
        $config = $target->config;
        $api = $this->githubApi($target);
        $source = ['branch' => (string) ($config['branch'] ?? 'main'), 'path' => '/'];

        if (! $this->github($api->get('pages'), [404], 'Pages')) {
            $this->github($api->post('pages', ['source' => $source]), [], 'Pages');
        }
        $this->github($api->put('pages', ['source' => $source, 'cname' => self::customDomain($target)]), [], 'Pages');
        $pages = (array) $this->github($api->get('pages'), [], 'Pages');

        $result = ['status' => $pages['status'] ?? null, 'url' => $pages['html_url'] ?? null];
        $target->update(['config' => [...$config, 'pages' => true, 'pages_status' => $result['status'], 'pages_url' => $result['url']]]);

        return $result;
    }

    /** Where visitors see what is sent to this destination, so where a push is checked: null when we don't know. */
    public static function publicAddress(SiteDeployTarget $target): ?string
    {
        $address = ($target->config['public_url'] ?? null) ?: ($target->club->settings['static_site_url'] ?? null) ?: ($target->config['pages_url'] ?? null);

        return $address ? rtrim((string) $address, '/') : null;
    }

    /** The lodge's own domain for this destination (for GitHub Pages' CNAME), not a github.io address. */
    public static function customDomain(SiteDeployTarget $target): ?string
    {
        $address = ($target->config['public_url'] ?? null) ?: ($target->club->settings['static_site_url'] ?? null);
        $host = $address ? strtolower((string) parse_url((string) $address, PHP_URL_HOST)) : '';

        return $host !== '' && ! str_ends_with($host, '.github.io') ? $host : null;
    }

    /** What a push sends as VERSION_FILE: the version's id, then when it was built. */
    public static function versionFile(SiteRelease $release): string
    {
        return $release->id."\n".$release->created_at?->toIso8601String()."\n";
    }

    /**
     * Reads VERSION_FILE from the destination's public address: null when it shows the deploy's version, otherwise what
     * is wrong. Throws for an address we may not fetch (not public), which no retry will change. Only the address the
     * name resolved to is contacted and redirects are not followed, so a lodge's setting cannot reach our own network.
     */
    public function check(SiteDeploy $deploy): ?string
    {
        $address = $deploy->target ? self::publicAddress($deploy->target) : null;

        if (! $address) {
            return 'There is no public address to check.';
        }

        $url = $address.'/'.self::VERSION_FILE;
        $host = (string) parse_url($url, PHP_URL_HOST);
        $port = parse_url($url, PHP_URL_PORT) ?: (parse_url($url, PHP_URL_SCHEME) === 'http' ? 80 : 443);
        $ip = FtpConnection::publicAddress($host);

        try {
            $response = Http::timeout(10)->connectTimeout(5)->withoutRedirecting()
                ->withOptions(['curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"]]])
                ->get($url, ['t' => now()->timestamp]); // past a cache that would still hold the last version
        } catch (ConnectionException) {
            return "{$address} did not answer.";
        }

        if ($response->redirect()) {
            return "{$address} sends visitors on to ".$response->header('Location').'. Set that as the public address.';
        }
        if (! $response->successful()) {
            return "{$address} answered {$response->status()} when asked which version it shows.";
        }

        $seen = trim((string) strtok($response->body(), "\n"));

        return match (true) {
            $seen === (string) $deploy->site_release_id => null,
            ctype_digit($seen) => "{$address} still shows version {$seen}.",
            default => "{$address} does not show a version from Tracing Board.",
        };
    }

    private function githubApi(SiteDeployTarget $target): PendingRequest
    {
        return Http::withToken((string) $target->config['token'])->acceptJson()->timeout(60)
            ->baseUrl('https://api.github.com/repos/'.$target->config['repository']);
    }

    /**
     * cPanel's Git Version Control runs these tasks when it deploys the repository: copy the site into the folder under
     * the account's home (for example public_html), leaving the repository's own files behind. Nothing is deleted there.
     */
    public static function cpanelYaml(string $folder): string
    {
        $folder = trim($folder, '/ ');

        return "---\ndeployment:\n  tasks:\n    - export DEPLOYPATH=\$HOME/{$folder}/\n"
            .'    - /bin/rsync -a --exclude=.git --exclude=.cpanel.yml --exclude='.StaticSiteBuilder::MANIFEST." ./ \$DEPLOYPATH\n";
    }

    /**
     * A GitHub answer as an array, null for one of the allowed "not there" statuses, or a readable error.
     *
     * @param  list<int>  $missing
     * @param  string  $permission  the token permission the call needs, named in the error
     * @return array<string, mixed>|null
     */
    private function github(Response $response, array $missing = [], string $permission = 'Contents'): ?array
    {
        if (in_array($response->status(), $missing, true)) {
            return null;
        }

        if ($response->failed()) {
            throw new StaticSiteException(match ($response->status()) {
                401 => 'GitHub refused the token. It may have expired or been revoked.',
                403, 404 => 'GitHub would not let the token write to that repository. It needs "'.$permission.': read and write" on it.',
                409, 422 => 'GitHub refused the change: '.($response->json('message') ?: 'check the branch name.'),
                default => 'GitHub answered '.$response->status().'.',
            });
        }

        return (array) $response->json();
    }

    /**
     * What to send (assets first, pages last) and what to remove (only files a previous push sent).
     *
     * @param  array<string, string>  $local
     * @param  array<array-key, mixed>  $remote  read back from the server or repository, so not trusted to be well formed
     * @return array{0: list<string>, 1: list<string>}
     */
    private function diff(array $local, array $remote): array
    {
        unset($local[StaticSiteBuilder::MANIFEST], $remote[StaticSiteBuilder::MANIFEST]);

        $changed = array_keys(array_filter($local, fn (string $hash, string $path) => ($remote[$path] ?? null) !== $hash, ARRAY_FILTER_USE_BOTH));
        usort($changed, fn (string $a, string $b) => [str_ends_with($a, '.html'), $a] <=> [str_ends_with($b, '.html'), $b]);

        $removed = array_values(array_filter(array_keys($remote), fn ($path) => is_string($path) && ! isset($local[$path]) && ! str_contains($path, '..')));

        return [$changed, $removed];
    }
}
