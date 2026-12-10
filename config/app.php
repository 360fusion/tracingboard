<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application, which will be used when the
    | framework needs to place the application's name in a notification or
    | other UI elements where an application name needs to be displayed.
    |
    */

    'name' => env('APP_NAME', 'Tracing Board'),

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    */

    'env' => env('APP_ENV', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => (bool) env('APP_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | This URL is used by the console to properly generate URLs when using
    | the Artisan command line tool. You should set this to the root of
    | the application so that it's available within Artisan commands.
    |
    */

    'url' => env('APP_URL', 'http://localhost'),

    // Where to report a security problem; /.well-known/security.txt is only served when this is set.
    'security_contact' => env('SECURITY_CONTACT_EMAIL'),

    // Who hears when a job fails or a new kind of error happens (comma-separated); empty means the superadmins.
    'ops_alert_emails' => env('OPS_ALERT_EMAILS'),
    'ops_alerts_always' => (bool) env('OPS_ALERTS_ALWAYS', false),

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions. The timezone
    | is set to "UTC" by default as it is suitable for most use cases.
    |
    */

    'timezone' => 'UTC',

    /*
    | Whether the content security policy is enforced. It is enforced in production and only reported (browsers log
    | violations to the console, nothing is blocked) everywhere else, so a staging site shows what would break first.
    | Set CSP_ENFORCE=true or false to override either way.
    */
    'csp_enforce' => (bool) env('CSP_ENFORCE', env('APP_ENV') === 'production'),

    /*
    | A shared password in front of a staging site, so neither people nor crawlers can open it. Off while the password
    | is empty, and never applied in production (RequireStagingPassword).
    */
    /*
    | TRUSTED_PROXIES: comma separated IPs, or * for a load balancer or Cloudflare's proxy in front, so HTTPS, the client
    | IP and rate limits are read correctly. Leave it empty while visitors reach this server directly. Read here (not in
    | bootstrap/app.php, which runs before .env is loaded) and applied in AppServiceProvider.
    */
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    'staging_password' => [
        'user' => env('STAGING_USER', 'staging'),
        'password' => env('STAGING_PASSWORD'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Invitation-only
    |--------------------------------------------------------------------------
    |
    | While Tracing Board is invitation-only, nobody can make an account except through a lodge (its invitation or
    | its own join link, /register?club=...), and the lodge directory is for signed-in members. Lodges ask for access
    | through the contact form. Turn these on to open sign-up or show the directory to everyone.
    */
    'public_registration' => (bool) env('PUBLIC_REGISTRATION', false),
    'public_directory' => (bool) env('PUBLIC_DIRECTORY', false),

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by Laravel's translation / localization methods. This option can be
    | set to any locale for which you plan to have translation strings.
    |
    */

    'locale' => env('APP_LOCALE', 'en'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is utilized by Laravel's encryption services and should be set
    | to a random, 32 character string to ensure that all encrypted values
    | are secure. You should do this prior to deploying the application.
    |
    */

    /*
    | The password of the demo accounts made by DemoLodgesSeeder (staging only; set it in the server's .env).
    */
    'demo_password' => env('DEMO_PASSWORD'),

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', (string) env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache", "array"
    |
    */

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

];
