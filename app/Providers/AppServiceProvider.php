<?php

namespace App\Providers;

use App\Catalog\ProviderCacheContext;
use App\Catalog\ProviderHealth;
use App\Http\ClientAddress;
use App\Library\LibraryProjector;
use App\Library\MutationContext;
use App\Policies\PersonalAccessTokenPolicy;
use App\Support\Database\LibrarySqliteConnector;
use App\Support\LangCheck;
use App\Support\LangFiles;
use App\Support\Locales;
use App\Support\PublicUrl;
use App\Support\TranslationProgress;
use App\Tasks\AbandonedRuns;
use App\Tasks\Liveness\BeatingProcess;
use App\Tasks\Liveness\Heartbeat;
use Dedoc\Scramble\Scramble;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use LogicException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Scramble only writes the spec (`scramble:export`); the instance
        // serves no docs pages, so the package's routes stay off.
        Scramble::ignoreDefaultRoutes();

        $this->app->bind('db.connector.sqlite', LibrarySqliteConnector::class);

        // One for the process, so every provider client sees the refresh in
        // progress and skips its cache; fresh() puts the flag back itself.
        $this->app->singleton(ProviderCacheContext::class);

        // One for the process: what it last wrote of each provider's health
        // spares a refresh writing the same state for every request it sends.
        $this->app->singleton(ProviderHealth::class);

        // One for the process, like the health above: what it last wrote of
        // its sign of life spares the worker a write on every loop.
        $this->app->singleton(Heartbeat::class);

        // Where the current mutation came from. Scoped, not singleton: the
        // queue worker resets scoped instances between jobs, so one import
        // cannot stamp its source onto the next job's mutations.
        $this->app->scoped(MutationContext::class);

        // One per request or job: the batch an import opens has to be the
        // one its writes' listener sees, and the next job starts without it.
        $this->app->scoped(LibraryProjector::class);

        $this->app->bind(LangFiles::class, fn (): LangFiles => new LangFiles(lang_path()));
        $this->app->bind(LangCheck::class, fn (): LangCheck => new LangCheck(
            $this->app->make(LangFiles::class),
            Locales::fallback(),
            [app_path(), resource_path('js'), resource_path('views')],
        ));
        $this->app->bind(TranslationProgress::class, fn (): TranslationProgress => new TranslationProgress($this->app->make(LangFiles::class), Locales::fallback()));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // A relation read inside a loop is an N+1; outside production it
        // throws, so tests and dev catch it before a big library does.
        Model::preventLazyLoading(! $this->app->isProduction());

        // The worker's sign of life: every loop, idle or not, and every job
        // it finishes.
        Event::listen([Looping::class, JobProcessed::class], fn () => $this->app->make(Heartbeat::class)->beat(BeatingProcess::Worker));

        // Every queue entry names the task run its job carries, so a run whose
        // job left the queue can be told from one still waiting or at work.
        Queue::createPayloadUsing(fn (string $connection, ?string $queue, array $payload): array => AbandonedRuns::stamp($payload));

        // The scheduler's first tick waits for the next whole minute; its
        // start is a sign of life too, or an instance back after a night off
        // reads the last beat from before it went down as a stall.
        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if ($event->command === 'schedule:work') {
                $this->app->make(Heartbeat::class)->beat(BeatingProcess::Scheduler);
            }
        });

        // Everything a signed-in person clicks: pages, and the writes the
        // pages send through ui/v1. A ceiling for a runaway tab, not a pace
        // a person reaches. 'auth' runs before this limiter; the address only
        // stands in for the type.
        RateLimiter::for('web', fn (Request $request): Limit => Limit::perMinute(self::limit('web'))
            ->by((string) ($request->user()->id ?? ClientAddress::bucket($request))));

        // Search / discover / detail pages fan out to the upstream provider;
        // without a ceiling of their own a session could burn the provider's
        // rate limit and cost.
        RateLimiter::for('providers', fn (Request $request): Limit => Limit::perMinute(self::limit('provider_pages'))
            ->by((string) ($request->user()->id ?? ClientAddress::bucket($request))));

        // The public iCal feed: per subscription, and per address so that guessing
        // tokens does not get a fresh budget with every guess.
        RateLimiter::for('ical', fn (Request $request): array => [
            Limit::perMinute(self::limit('ical_per_feed'))->by('t:'.(string) $request->route('token')),
            Limit::perMinute(self::limit('ical_per_ip'))->by('ip:'.ClientAddress::bucket($request)),
        ]);

        // Ids in paths are numbers; anything else is a 404 at the router
        // instead of a lookup.
        Route::patterns([
            'list' => '[0-9]+',
            'item' => '[0-9]+',
            'play' => '[0-9]+',
            'endpoint' => '[0-9]+',
            'connection' => '[0-9]+',
        ]);

        // Scripts are allowed to be busier than a person clicking, but a
        // runaway loop still must not hammer the instance (or, through it,
        // the upstream providers). 'auth:sanctum' runs before this limiter,
        // so the token's user is normally present; the address is the fallback.
        RateLimiter::for('api', fn (Request $request): Limit => Limit::perMinute(self::limit('api'))
            ->by((string) (Auth::id() ?? ClientAddress::bucket($request))));

        // The MCP server's own calls (the handshake, the list of tools), on a
        // count apart: what its tools ask of API v1 counts under 'api'.
        RateLimiter::for('mcp', fn (Request $request): Limit => Limit::perMinute(self::limit('api'))
            ->by((string) (Auth::id() ?? ClientAddress::bucket($request))));

        // Two ceilings, because the two abuses differ: one endpoint's token
        // leaking (per token) and somebody spraying the instance (per address).
        RateLimiter::for('webhooks', fn (Request $request): array => [
            Limit::perMinute(self::limit('webhooks_per_endpoint'))->by('t:'.(string) $request->route('token')),
            Limit::perMinute(self::limit('webhooks_per_ip'))->by('ip:'.ClientAddress::bucket($request)),
        ]);

        // Forms an anonymous visitor can submit in a loop: each attempt creates
        // an account or sends an e-mail. Per address; the login form has a limiter
        // of its own below.
        RateLimiter::for('account-forms', fn (Request $request): Limit => Limit::perMinute(self::limit('account_forms'))
            ->by(ClientAddress::bucket($request)));

        // Settings actions that read or write a whole library (import upload,
        // export, running a task). Generous for a person, a wall for a loop.
        RateLimiter::for('library-heavy', fn (Request $request): Limit => Limit::perMinute(self::limit('library_heavy'))
            ->by((string) $request->user()?->id));

        // Settings buttons that reach outside the instance, per user.
        foreach (['channel-test' => 'channel_test', 'webhook-test' => 'webhook_test', 'integration-test' => 'integration_test', 'connections' => 'connections'] as $limiter => $limit) {
            RateLimiter::for($limiter, fn (Request $request): Limit => Limit::perMinute(self::limit($limit))
                ->by((string) $request->user()?->id));
        }

        // The login form counts wrong passwords from an address; this caps
        // every attempt from it, a right password too.
        RateLimiter::for('login', fn (Request $request): Limit => Limit::perMinute(self::limit('login_per_ip'))
            ->by(ClientAddress::bucket($request)));

        RateLimiter::for('identity-sign-in', fn (Request $request): Limit => Limit::perMinute(self::limit('identity_sign_in'))
            ->by(ClientAddress::bucket($request)));

        // The reset link goes into someone's mailbox, so it carries the
        // instance's address; the request's host is the sender's to choose.
        ResetPassword::createUrlUsing(function (mixed $user, string $token): string {
            if (! $user instanceof CanResetPassword) {
                throw new LogicException('A reset link goes to an account.');
            }

            return PublicUrl::to(route('password.reset', ['token' => $token, 'email' => $user->getEmailForPasswordReset()], absolute: false));
        });

        // Sanctum's model lives outside App\Models, so discovery misses it.
        Gate::policy(PersonalAccessToken::class, PersonalAccessTokenPolicy::class);
    }

    /** Requests a minute, from `tracker.rate_limits`. */
    private static function limit(string $name): int
    {
        return config()->integer("tracker.rate_limits.{$name}");
    }
}
