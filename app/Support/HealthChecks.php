<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Launchpad\Health\Heartbeat;
use RuntimeException;
use Throwable;

/**
 * Whether this install is set up to be live: what `php artisan app:doctor` runs after a deploy. Each check says what to
 * fix. Nothing here changes anything.
 */
final class HealthChecks
{
    /**
     * What /up checks for an uptime monitor: the database answers, and the scheduler and a queue worker have each left
     * Launchpad's heartbeat in the last five minutes (both beat every minute). Throws, so /up answers 500, saying what
     * is wrong. The scheduler and queue are not checked on local and test installs, where they usually are not running.
     */
    public static function assertLive(): void
    {
        DB::select('select 1');

        if (app()->environment('local', 'testing')) {
            return;
        }

        if (! Heartbeat::seen('scheduler')) {
            throw new RuntimeException('The scheduler has not run in the last five minutes (cron: php artisan schedule:run every minute).');
        }

        if (! Heartbeat::seen('queue')) {
            throw new RuntimeException('No queue worker has run a job in the last five minutes: start or restart the workers.');
        }
    }

    /**
     * @return list<array{name: string, ok: bool, detail: string}>
     */
    public static function run(): array
    {
        $checks = [];
        $add = function (string $name, bool $ok, string $detail) use (&$checks) {
            $checks[] = ['name' => $name, 'ok' => $ok, 'detail' => $detail];
        };

        $add('Environment', app()->isProduction(), 'APP_ENV is '.app()->environment().' (production on a live site)');
        $add('Debug off', ! config('app.debug'), 'APP_DEBUG must be false: debug pages show settings and secrets');
        $add('App key', filled(config('app.key')), 'APP_KEY (php artisan key:generate)');

        $url = (string) config('app.url');
        $add('App address', str_starts_with($url, 'https://') && ! preg_match('#//(localhost|127\.|[^/]*\.test)#', $url), "APP_URL is {$url}: links in emails are built from it, so it must be the live https address");
        $add('Secure cookies', (bool) config('session.secure'), 'SESSION_SECURE_COOKIE=true on a site served over https');
        // Whether a proxy is in front cannot be seen from here, so this only reports the setting.
        $proxies = (string) config('app.trusted_proxies');
        $add('Proxies trusted', true, $proxies !== ''
            ? "TRUSTED_PROXIES is {$proxies}"
            : 'TRUSTED_PROXIES is not set: right while visitors reach this server directly. Set it if a load balancer or Cloudflare\'s proxy (orange cloud) is put in front, or the client IP and https are read wrongly');

        // Without these each page reads every config file and registers every route again: run php artisan optimize on deploy.
        $add('Config and routes cached', app()->configurationIsCached() && app()->routesAreCached() && app()->eventsAreCached(), 'php artisan optimize after each deploy (config, routes, events and views); without it every page is slower');

        $driver = DB::connection()->getDriverName();
        $add('Database', $driver === 'pgsql', "Running on {$driver}. PostgreSQL is the intended database: financial rows are protected from cascade deletes there");

        $add('Mail driver', ! in_array(config('mail.default'), ['log', 'array'], true), 'MAIL_MAILER is '.config('mail.default').': with log or array nothing is sent, and sign-up email confirmation is switched off');
        $from = (string) config('mail.from.address');
        $add('Mail from address', filled($from) && ! str_contains($from, 'example.'), "MAIL_FROM_ADDRESS is {$from}");

        $queue = (string) config('queue.default');
        $add('Queue driver', $queue !== 'sync', "QUEUE_CONNECTION is {$queue}: emails are queued, and sync sends them while the visitor waits");

        if ($queue === 'database') {
            $oldest = DB::table('jobs')->whereNull('reserved_at')->min('available_at');
            $waiting = $oldest !== null && (time() - (int) $oldest) > 600;
            $add('Queue worker', ! $waiting, $waiting ? 'A job has waited over 10 minutes: start or restart the workers (php artisan queue:work --queue=transactional,default,bulk, and a second one with --queue=sites)' : 'Nothing is waiting. One worker must run --queue=transactional,default,bulk and another --queue=sites (website builds and sends)');
        }

        $cache = (string) config('cache.default');
        try {
            $answers = Cache::put('app-doctor', true, 10) && Cache::pull('app-doctor') === true;
        } catch (Throwable $error) {
            $answers = false;
            $cache .= ' ('.$error->getMessage().')';
        }
        $add('Cache store', $answers && $cache === 'redis', "CACHE_STORE is {$cache}: use redis, with a CACHE_PREFIX and REDIS_PREFIX of this site's own. On database every queue worker asks the database every few seconds whether to restart, so a database restart turns into error alerts");

        $failed = DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count();
        $add('Failed jobs', $failed === 0, "{$failed} job(s) failed in the last day (php artisan queue:failed)");

        $migrator = app('migrator');
        $pending = array_diff(array_keys($migrator->getMigrationFiles($migrator->paths() + [database_path('migrations')])), $migrator->getRepository()->getRan());
        $add('Migrations', $pending === [], $pending === [] ? 'All have run' : count($pending).' not run yet (php artisan migrate --force)');

        $alertsTo = OpsAlerts::recipients();
        $add('Alerts', $alertsTo !== [], $alertsTo === [] ? 'Nobody would hear about failed jobs or new errors: set OPS_ALERT_EMAILS (or make someone a superadmin)' : 'Failed jobs and new errors are emailed to '.implode(', ', $alertsTo).'. Point an uptime monitor at '.url('/up'));
        $add('Security contact', filled(config('app.security_contact')), 'SECURITY_CONTACT_EMAIL: shown at /.well-known/security.txt so people know where to report a problem');
        $add('Storage link', is_link(public_path('storage')) || is_dir(public_path('storage')), 'php artisan storage:link: uploaded photos and files are served from it');

        $add('Website notifications', filled(config('services.webpush.public_key')) && filled(config('services.webpush.private_key')), 'WEB_PUSH_PUBLIC_KEY and WEB_PUSH_PRIVATE_KEY (php artisan app:make-web-push-keys, once): without them the website cannot send phone notifications');

        if (config('platform_payments.enabled')) {
            $missing = array_keys(array_filter([
                'PLATFORM_STRIPE_SECRET' => blank(config('platform_payments.stripe_secret')),
                'STRIPE_CONNECT_CLIENT_ID' => blank(config('platform_payments.connect_client_id')),
                'STRIPE_CONNECT_WEBHOOK_SECRET' => blank(config('platform_payments.connect_webhook_secret')),
                'PLATFORM_PAYMENT_TERMS_URL' => blank(config('platform_payments.terms_url')),
            ]));
            $add('Platform payments', $missing === [], $missing === [] ? 'Stripe Connect settings are in' : 'EVENTS_PLATFORM_PAYMENTS is on but these are missing: '.implode(', ', $missing));
        }

        $superadmins = User::where('is_super_admin', true)->get(['id', 'email', 'two_factor_confirmed_at']);
        $without = $superadmins->whereNull('two_factor_confirmed_at')->pluck('email');
        $add('Superadmins', $superadmins->isNotEmpty() && $without->isEmpty(), $superadmins->isEmpty() ? 'There is no superadmin (php artisan superadmin:grant {email})' : ($without->isEmpty() ? $superadmins->count().' with 2FA on' : 'No 2FA yet, so locked out of /superadmin: '.$without->implode(', ')));

        return $checks;
    }
}
