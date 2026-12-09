<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\BuildsWebsiteScreens;
use App\Http\Middleware\IdentifyTenantByDomain;
use App\Http\Requests\PageAdmin\SaveSiteDeployTargetRequest;
use App\Jobs\BuildStaticSite;
use App\Jobs\DeployStaticSite;
use App\Models\Club;
use App\Models\SiteDeploy;
use App\Models\SiteDeployTarget;
use App\Models\SiteRelease;
use App\Services\StaticSite\SiteDeployer;
use App\Services\StaticSite\StaticSiteBuilder;
use App\Services\StaticSite\StaticSiteException;
use App\Support\ClubDomain;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipStream\ZipStream;

/**
 * The website builder's Publish screen: build the club's website as static files (one folder per version), switch
 * which version is live, serve it on the lodge's domain, download it as a zip, and push it to an FTP(S) server or a
 * GitHub repository. Under /{club}/admin/pages, so it needs the edit_website capability.
 */
class StaticSiteController extends Controller
{
    use BuildsWebsiteScreens;

    public function show(string $clubSlug): Response
    {
        $club = $this->findClub($clubSlug);

        return $this->builderScreen($clubSlug, 'publish', extra: ['publishing' => $this->publishing($club)]);
    }

    public function build(Request $request, string $clubSlug): RedirectResponse
    {
        $club = $this->findClub($clubSlug);
        $release = BuildStaticSite::request($club, $request->user());

        return back()->with('success', "Version {$release->id} is in the queue. You can follow it below until it is live.");
    }

    public function activate(string $clubSlug, int $releaseId, StaticSiteBuilder $builder): RedirectResponse
    {
        $release = $this->release($clubSlug, $releaseId);
        $builder->activate($release);

        return back()->with('success', 'Version '.$release->id.' is now the live version.');
    }

    /**
     * Shows a version as visitors would see it, under this screen's address, before it is made live. The files use
     * root addresses (/about/, /build/...), so they are pointed at this address as they are sent: links and images in
     * the pages and their data, and the code's own /build/ path in its JS and CSS, so a version loads its own code.
     */
    public function preview(string $clubSlug, int $releaseId, string $path = ''): SymfonyResponse
    {
        $release = $this->release($clubSlug, $releaseId);
        $root = (string) realpath($release->path());
        $prefix = "/{$clubSlug}/admin/pages/publish/releases/{$releaseId}/preview";
        $path = '/'.ltrim(rawurldecode($path), '/');

        $file = null;
        if (! str_contains($path, '..') && ! preg_match('#/\.#', $path)) {
            foreach ([$path, rtrim($path, '/').'/index.html'] as $candidate) {
                $found = realpath($root.$candidate);
                if ($found && is_file($found) && str_starts_with($found, $root.DIRECTORY_SEPARATOR)) {
                    $file = $found;
                    break;
                }
            }
        }

        $status = $file ? 200 : 404;
        $file ??= $root.'/404.html';
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $type = IdentifyTenantByDomain::STATIC_TYPES[$extension] ?? null;
        abort_unless($type && is_file($file), 404);

        $headers = ['Content-Type' => $type, 'Cache-Control' => 'private, no-store'];

        if (! in_array($extension, ['html', 'js', 'css'], true)) {
            return new BinaryFileResponse($file, $status, $headers);
        }

        $body = (string) file_get_contents($file);
        $escaped = str_replace('/', '\\/', $prefix);

        // A version built for a folder (https://example.org/lodge) is put back to root addresses first.
        $folder = StaticSiteBuilder::basePath($release->club);
        if ($folder !== '') {
            $body = str_replace(['="'.$folder.'/', '"'.str_replace('/', '\\/', $folder).'\\/', ',"base":"'.str_replace('/', '\\/', $folder).'"', $folder.'/build/'], ['="/', '"\\/', '', '/build/'], $body);
        }

        if ($extension === 'html') {
            $body = (string) preg_replace('~((?:href|src|action|content)=")/(?!/)~', '$1'.$prefix.'/', $body);
            // In the page's data: every root address except /site/... links, which the page turns into addresses itself.
            $body = (string) preg_replace('~"\\\\/(?!site\\\\/|\\\\/)~', '"'.str_replace('\\', '\\\\', $escaped).'\\\\/', $body);
            // Last, so these aren't given the prefix twice: full links to where the site lives.
            $site = StaticSiteBuilder::siteAddress($release->club);
            if ($site) {
                $body = str_replace([$site.'/', str_replace('/', '\\/', $site).'\\/'], [$prefix.'/', $escaped.'\\/'], $body);
            }
            $body = str_replace('"staticSite":{', '"staticSite":{"base":"'.$escaped.'",', $body);
        } else {
            $body = str_replace('/build/', $prefix.'/build/', $body);
        }

        return response($body, $status, $headers);
    }

    public function download(string $clubSlug, int $releaseId): StreamedResponse
    {
        $release = $this->release($clubSlug, $releaseId);
        $name = Str::slug($release->club->name).'-website-'.$release->id.'.zip';

        return response()->streamDownload(function () use ($release) {
            $zip = new ZipStream(sendHttpHeaders: false);

            foreach (File::allFiles($release->path(), true) as $file) {
                $zip->addFileFromPath(fileName: str_replace('\\', '/', $file->getRelativePathname()), path: $file->getPathname());
            }

            $zip->finish();
        }, $name, ['Content-Type' => 'application/zip']);
    }

    public function serve(Request $request, string $clubSlug): RedirectResponse
    {
        $club = $this->findClub($clubSlug);
        $serve = $request->boolean('serve');

        abort_if($serve && ! SiteRelease::where('club_id', $club->id)->where('status', 'ready')->exists(), 422, 'Build a version of the website first.');

        $club->update(['settings' => array_merge($club->settings ?? [], ['static_site_serve' => $serve])]);

        return back()->with('success', $serve ? 'Your domain now shows the published version.' : 'Your domain now shows the website as you edit it.');
    }

    /**
     * Where the files will live when the lodge hosts them itself: the scheme, host and the folder, if the site lives in
     * one (https://example.org/lodge); a query or fragment is dropped.
     */
    public function address(Request $request, string $clubSlug): RedirectResponse
    {
        $club = $this->findClub($clubSlug);
        $url = $request->validate(['site_url' => ['nullable', 'url:https', 'max:255', function (string $attribute, mixed $value, \Closure $fail) {
            if (preg_match('#^(/[A-Za-z0-9_~-][A-Za-z0-9._~-]*)*/?$#', (string) parse_url((string) $value, PHP_URL_PATH)) !== 1) {
                $fail('A folder in the address can only use letters, numbers, dashes, dots and underscores.');
            }
        }]])['site_url'] ?? null;
        $address = $url ? 'https://'.strtolower((string) parse_url($url, PHP_URL_HOST)).rtrim((string) parse_url($url, PHP_URL_PATH), '/') : null;

        $club->update(['settings' => array_merge($club->settings ?? [], ['static_site_url' => $address])]);

        return back()->with('success', $address ? 'Saved. The next version uses '.$address.'.' : 'Saved.');
    }

    public function saveTarget(SaveSiteDeployTargetRequest $request, string $clubSlug): RedirectResponse
    {
        $club = $this->findClub($clubSlug);
        $data = $request->validated();
        $target = isset($data['id'])
            ? SiteDeployTarget::where('club_id', $club->id)->findOrFail($data['id'])
            : new SiteDeployTarget(['club_id' => $club->id]);

        $server = fn (int $port) => ['host' => strtolower($data['host']), 'port' => (int) ($data['port'] ?? $port), 'username' => $data['username'], 'path' => trim((string) ($data['path'] ?? ''), '/ ')];
        $config = match ($data['type']) {
            'github' => ['repository' => $data['repository'], 'branch' => $data['branch'], 'cpanel_path' => trim((string) ($data['cpanel_path'] ?? ''), '/ '), 'token' => $data['token'] ?? null],
            'cpanel' => [...$server(2083), 'token' => $data['token'] ?? null],
            'sftp' => [...$server(22), 'password' => $data['password'] ?? null],
            default => [...$server(21), 'password' => $data['password'] ?? null, 'insecure' => (bool) ($data['insecure'] ?? false)],
        };

        $config['auto_send'] = (bool) ($data['auto_send'] ?? false);
        $config['public_url'] = filled($data['public_url'] ?? null) ? rtrim($data['public_url'], '/') : null;

        // A blank password or token on an edit keeps the saved one (it is never sent back to the browser).
        $secret = in_array($data['type'], ['github', 'cpanel'], true) ? 'token' : 'password';
        if (blank($config[$secret]) && $target->exists && $target->type === $data['type']) {
            $config[$secret] = $target->config[$secret] ?? null;
        }

        // The SFTP server's remembered key stays only while it is still the same server.
        $old = $target->exists ? $target->config : [];
        if ($data['type'] === 'sftp' && isset($old['host_key']) && ($old['host'] ?? null) === $config['host'] && (int) ($old['port'] ?? 0) === $config['port']) {
            $config['host_key'] = $old['host_key'];
        }
        // GitHub Pages stays on while it is still the same repository.
        if ($data['type'] === 'github' && ! empty($old['pages']) && ($old['repository'] ?? null) === $config['repository']) {
            $config += collect($old)->only(['pages', 'pages_status', 'pages_url'])->all();
        }

        $target->fill(['type' => $data['type'], 'name' => $data['name'], 'config' => $config])->save();

        return back()->with('success', 'Saved.');
    }

    public function destroyTarget(string $clubSlug, int $targetId): RedirectResponse
    {
        $club = $this->findClub($clubSlug);
        SiteDeployTarget::where('club_id', $club->id)->findOrFail($targetId)->delete();

        return back()->with('success', 'Removed.');
    }

    public function deploy(Request $request, string $clubSlug, int $targetId): RedirectResponse
    {
        $club = $this->findClub($clubSlug);
        $target = SiteDeployTarget::where('club_id', $club->id)->findOrFail($targetId);
        $releaseId = $request->integer('release_id');

        $release = $releaseId
            ? $this->release($clubSlug, $releaseId)
            : SiteRelease::where('club_id', $club->id)->get()->first(fn (SiteRelease $release) => $release->isCurrent());

        abort_unless($release !== null, 422, 'Build a version of the website first.');

        $deploy = SiteDeploy::create([
            'club_id' => $club->id, 'site_deploy_target_id' => $target->id, 'site_release_id' => $release->id,
            'user_id' => $request->user()?->id, 'status' => 'queued',
        ]);
        DeployStaticSite::dispatch($deploy);

        return back()->with('success', 'Sending version '.$release->id.' to '.$target->name.'.');
    }

    /** Turns on GitHub Pages for a GitHub destination, or refreshes what GitHub says about it. */
    public function githubPages(string $clubSlug, int $targetId, SiteDeployer $deployer): RedirectResponse
    {
        $club = $this->findClub($clubSlug);
        $target = SiteDeployTarget::where('club_id', $club->id)->where('type', 'github')->findOrFail($targetId);

        try {
            $pages = $deployer->githubPages($target);
        } catch (StaticSiteException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'GitHub Pages is on'.($pages['url'] ? ' at '.$pages['url'] : '').'. Send the live version to publish it there.');
    }

    private function release(string $clubSlug, int $releaseId): SiteRelease
    {
        $club = $this->findClub($clubSlug);
        $release = SiteRelease::where('club_id', $club->id)->where('status', 'ready')->findOrFail($releaseId);

        abort_unless(is_dir($release->path()), 404);

        return $release;
    }

    /**
     * @return array<string, mixed>
     */
    private function publishing(Club $club): array
    {
        $releases = SiteRelease::where('club_id', $club->id)->with('creator:id,name')->latest('id')->limit(10)->get();
        // The newest check of each destination.
        $checks = SiteDeploy::whereIn('id', SiteDeploy::selectRaw('max(id)')->where('club_id', $club->id)->whereNotNull('check_status')->groupBy('site_deploy_target_id'))
            ->get()->keyBy('site_deploy_target_id');

        return [
            'serving' => ! empty($club->settings['static_site_serve']),
            'domain' => ClubDomain::isLive($club) ? $club->custom_domain : null,
            'site_url' => $club->settings['static_site_url'] ?? null,
            // Null when neither an address nor a domain says where the site lives: the screen asks for one.
            'site_address' => StaticSiteBuilder::siteAddress($club),
            'releases' => $releases->map(fn (SiteRelease $release) => [
                'id' => $release->id,
                'status' => $release->status,
                'automatic' => $release->automatic,
                'scheduled_for' => $release->scheduled_for?->toIso8601String(),
                // How many websites (of every club) are due to build before this one.
                'ahead' => $release->status === 'queued' && ! $release->scheduled_for?->isFuture()
                    ? SiteRelease::where('id', '!=', $release->id)->where(fn ($query) => $query->where('status', 'building')
                        ->orWhere(fn ($query) => $query->where('status', 'queued')->where('scheduled_for', '<', $release->scheduled_for)))->count()
                    : null,
                'is_current' => $release->status === 'ready' && $release->isCurrent(),
                'page_count' => $release->page_count,
                'pages_total' => $release->pages_total,
                'file_count' => $release->file_count,
                'bytes' => $release->bytes,
                'error' => $release->error,
                'created_by' => $release->creator?->name,
                'created_at' => $release->created_at?->toIso8601String(),
            ])->values(),
            'targets' => SiteDeployTarget::where('club_id', $club->id)->orderBy('name')->get()->each(fn (SiteDeployTarget $target) => $target->setRelation('club', $club))->map(fn (SiteDeployTarget $target) => [
                'id' => $target->id,
                'type' => $target->type,
                'name' => $target->name,
                // Everything but the password or token, which never leaves the server.
                ...collect($target->config)->except(['password', 'token'])->all(),
                'check_address' => SiteDeployer::publicAddress($target),
                'last_check' => ($check = $checks->get($target->id)) ? [
                    'release_id' => $check->site_release_id,
                    'status' => $check->check_status,
                    'message' => $check->check_message,
                    'checked_at' => $check->checked_at?->toIso8601String(),
                ] : null,
            ])->values(),
            'deploys' => SiteDeploy::where('club_id', $club->id)->with(['target:id,name', 'user:id,name'])->latest('id')->limit(15)->get()->map(fn (SiteDeploy $deploy) => [
                'id' => $deploy->id,
                'target' => $deploy->target?->name,
                'release_id' => $deploy->site_release_id,
                'status' => $deploy->status,
                'files_sent' => $deploy->files_sent,
                'files_deleted' => $deploy->files_deleted,
                'message' => $deploy->message,
                'check_status' => $deploy->check_status,
                'check_message' => $deploy->check_message,
                'user' => $deploy->user?->name,
                'created_at' => $deploy->created_at?->toIso8601String(),
            ])->values(),
        ];
    }
}
