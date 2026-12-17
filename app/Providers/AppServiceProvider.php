<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Auth;
use App\Auth\EncryptedUserProvider;
use App\Models\Event;
use App\Observers\EventObserver;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Trip planner model client. `ai_configs.ai_driver` wins when the table
        // is reachable, so an admin can switch driver without a deploy; the
        // env value is the fallback for a fresh checkout, for CI, and for the
        // window during `migrate` when the table does not exist yet.
        $this->app->bind(\App\Services\Trip\Ai\AiClient::class, function () {
            try {
                $driver = \App\Models\AiConfig::get('ai_driver')
                    ?? config('services.ai.driver', 'fake');
            } catch (\Throwable) {
                $driver = config('services.ai.driver', 'fake');
            }

            return match ($driver) {
                'claude' => new \App\Services\Trip\Ai\ClaudeClient(),
                // Anything unrecognised falls back to the driver that cannot
                // spend money, which is the safe direction for a typo.
                default  => new \App\Services\Trip\Ai\FakeClient(),
            };
        });
    }

    public function boot(): void
    {
        // Custom auth provider using blind-index hashes for encrypted email/mobile lookups
        Auth::provider('encrypted', fn($app, $config) => new EncryptedUserProvider($app['hash']));

        // Global pagination: per_page from request, default 15, hard cap 30
        Request::macro('perPage', function () {
            $perPage = (int) $this->input('per_page', config('constants.pagination.default'));
            return max(1, min($perPage, config('constants.pagination.max')));
        });

        $paginateSafe = function () {
            return $this->paginate(request()->perPage());
        };
        EloquentBuilder::macro('paginateSafe', $paginateSafe);
        QueryBuilder::macro('paginateSafe', $paginateSafe);
        Relation::macro('paginateSafe', $paginateSafe);

        // General read API: 60/min per authenticated user or IP
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Admin operations: 60/min per user (admins do more frequent CRUD)
        RateLimiter::for('admin', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Auth routes (login/register/googleAuth): 10/min per IP — brute-force protection
        RateLimiter::for('auth', function (Request $request) {
            return Limit::perMinute(10)->by($request->ip());
        });

        // OTP send/verify: 3/min per IP — prevents SMS cost abuse
        RateLimiter::for('otp', function (Request $request) {
            return Limit::perMinute(3)->by($request->ip());
        });

        // Write/mutation routes (create, update, delete): 30/min per user
        RateLimiter::for('writes', function (Request $request) {
            return Limit::perMinute(30)->by($request->user()?->id ?: $request->ip());
        });

        // File upload routes: 5/min per user — storage cost protection
        RateLimiter::for('uploads', function (Request $request) {
            return Limit::perMinute(5)->by($request->user()?->id ?: $request->ip());
        });

        // Trip generation: the only route that costs money per call. Hourly
        // and daily caps both come from ai_configs so an admin can tighten
        // them during a spike without a deploy — which matters because the
        // backend runs Octane and a deploy means a reload and a wait.
        RateLimiter::for('trip', function (Request $request) {
            $key = $request->user()?->id ?: $request->ip();

            /**
             * Only a call that could have cost something counts.
             *
             * Every tap used to, so a traveller refused five times for having
             * too few places in the cart — which never reaches the model and
             * never costs a paisa — had burned a quarter of their day's
             * allowance on nothing. The limit exists to cap spending, so it
             * counts spending.
             *
             * A failure the model DID answer (day_too_thin, a bad reply, a
             * generation that fell over) is deliberately absent from this
             * list: it reached the model and was billed, so it counts.
             */
            $billable = function ($response) {
                $body = json_decode((string) $response->getContent(), true);

                if (!is_array($body)) {
                    return true;        // unreadable: count it rather than let it through
                }

                if (($body['success'] ?? false) === true) {
                    return true;
                }

                return !in_array($body['data']['reason'] ?? null, [
                    'cart_too_small',
                    'cart_too_big',
                    'spend_ceiling',
                    'verification_required',
                    'insufficient_credits',
                    'town_not_found',
                ], true);
            };

            /**
             * The refusal, in our own envelope.
             *
             * Laravel's 429 body is its own shape, which the app read as an
             * unknown failure — and the screen turned Retry-After into
             * minutes, so a DAILY limit told the traveller to "give it a
             * minute" and then printed 1440 of them. `scope` lets the screen
             * say "tomorrow" for one and "in a few minutes" for the other.
             */
            $refuse = fn (string $scope) => fn ($request, array $headers) => response()->json([
                'success' => false,
                'message' => 'You have planned a lot of trips just now. Nothing is lost — your free plans are untouched.',
                'data'    => [
                    'reason'      => 'rate_limited',
                    'scope'       => $scope,
                    'retry_after' => (int) ($headers['Retry-After'] ?? 0),
                ],
            ], 429, $headers);

            // max(1, …) because a 0 in ai_configs would refuse every traveller
            // on the planet. The admin screen validates min:1, so this is only
            // reachable by editing the row directly — which is exactly when a
            // typo should not become an outage.
            return [
                Limit::perHour(max(1, (int) \App\Models\AiConfig::get('rate_limit_per_hour', 10)))
                    ->by("trip:h:{$key}")
                    ->after($billable)
                    ->response($refuse('hour')),
                Limit::perDay(max(1, (int) \App\Models\AiConfig::get('rate_limit_per_day', 20)))
                    ->by("trip:d:{$key}")
                    ->after($billable)
                    ->response($refuse('day')),
            ];
        });

        // Public query/enquiry submissions: 5/min per IP — bot-spam protection.
        // Humans never submit contact forms this fast; bots do.
        RateLimiter::for('queries', function (Request $request) {
            return Limit::perMinute(5)->by($request->user()?->id ?: $request->ip());
        });

        // The public places list (websites and their builds, search engines):
        // 30/min per IP. A full website build reads about 10 pages.
        RateLimiter::for('public', function (Request $request) {
            return Limit::perMinute(30)->by($request->ip());
        });

        // Model observers
        Event::observe(EventObserver::class);

        // Morph map for Banner polymorphic relation
        Relation::morphMap([
            'place' => \App\Models\Place::class,
            'site'  => \App\Models\Site::class,
        ]);
    }
}
