<?php

namespace App\Jobs;

use App\Models\SiteDeploy;
use App\Services\StaticSite\SiteDeployer;
use App\Services\StaticSite\StaticSiteBuilder;
use App\Services\StaticSite\StaticSiteException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * After a push, asks the destination's public address which version it shows (SiteDeployer::check), a few times over
 * about two minutes since hosts and GitHub Pages take a moment to update. Records live or not_showing on the deploy,
 * and on not_showing emails the website editors. A check overtaken by a later push to the same destination stops.
 */
class CheckStaticSiteLive implements ShouldQueue
{
    use Queueable;

    public const ATTEMPTS = 5;

    public const WAIT_SECONDS = 30;

    public function __construct(public SiteDeploy $deploy, public int $attempt = 1)
    {
        $this->onQueue('sites');
    }

    public static function start(SiteDeploy $deploy): void
    {
        $deploy->update(['check_status' => 'checking', 'check_message' => null, 'checked_at' => null]);
        self::dispatch($deploy)->delay(now()->addSeconds(self::WAIT_SECONDS));
    }

    public function handle(SiteDeployer $deployer): void
    {
        $deploy = $this->deploy->fresh(['club', 'target.club']);

        if (! $deploy || $deploy->check_status !== 'checking') {
            return;
        }
        if (SiteDeploy::where('site_deploy_target_id', $deploy->site_deploy_target_id)->where('id', '>', $deploy->id)->exists()) {
            $deploy->update(['check_status' => null]);

            return;
        }

        try {
            $problem = $deployer->check($deploy);
            $final = $problem === null || $this->attempt >= self::ATTEMPTS;
        } catch (StaticSiteException $e) {
            [$problem, $final] = [$e->getMessage(), true];
        }

        if (! $final) {
            self::dispatch($deploy, $this->attempt + 1)->delay(now()->addSeconds(self::WAIT_SECONDS));

            return;
        }

        $deploy->update(['check_status' => $problem ? 'not_showing' : 'live', 'check_message' => $problem ? mb_substr($problem, 0, 500) : null, 'checked_at' => now()]);

        if ($problem && $deploy->club) {
            $where = $deploy->target->name ?? 'its destination';
            StaticSiteBuilder::tellWebsiteEditors($deploy->club, "Your website was sent to {$where} but is not showing yet",
                "Version {$deploy->site_release_id} of {$deploy->club->name}'s website was sent to {$where}, but the website does not show it:\n\n{$problem}\n\nCheck the destination's public address on the Publish screen, and that your host serves the folder the files were sent to.");
        }
    }
}
