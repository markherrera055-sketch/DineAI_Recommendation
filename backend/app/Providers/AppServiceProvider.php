<?php

namespace App\Providers;

use App\Enums\AccountStatus;
use App\Listeners\RecordAuthenticationEvent;
use App\Models\User;
use App\Rules\NotCommonPassword;
use App\Services\Chatbot\AiClient;
use App\Services\Chatbot\IntentAnalyzer;
use App\Services\Chatbot\LocalModelAnalyzer;
use App\Services\IntentModel\ModelStore;
use App\Services\Recommendations\Collaborative\KnnModelStore;
use App\Services\Recommendations\Collaborative\Pseudonymizer;
use App\Services\Recommendations\RecommendationClock;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\NotPwnedVerifier;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /** Requests per minute one IP address may send to /api/login, across all emails. */
    private const LOGIN_REQUESTS_PER_IP = 30;

    /** Seconds to wait for the Have I Been Pwned range API before skipping the check. */
    private const PWNED_TIMEOUT_SECONDS = 5;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Laravel's default waits 30 seconds. If the service is unreachable the check is
        // skipped (fails open), so a network problem never blocks sign-up.
        $this->app->singleton(UncompromisedVerifier::class, fn ($app) => new NotPwnedVerifier(
            $app[HttpFactory::class],
            self::PWNED_TIMEOUT_SECONDS,
        ));

        // The trained intent model: inside Laravel ("local", the default) or the FastAPI service.
        $this->app->bind(ModelStore::class, fn () => ModelStore::fromConfig());
        $this->app->bind(IntentAnalyzer::class, fn ($app) => config('services.dineai_ai.driver') === 'service'
            ? $app->make(AiClient::class)
            : $app->make(LocalModelAnalyzer::class));

        // Collaborative (KNN) recommendations: their own model store, separate from the chatbot's.
        $this->app->bind(KnnModelStore::class, fn () => KnnModelStore::fromConfig());
        $this->app->bind(Pseudonymizer::class, fn () => Pseudonymizer::fromConfig());

        // The time recommendations are computed as of: now, except inside an offline evaluation.
        $this->app->scoped(RecommendationClock::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configurePasswordPolicy();
        $this->configureGates();

        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(self::LOGIN_REQUESTS_PER_IP)->by('login-ip:'.$request->ip()));

        // Sign-ins, failed attempts, lockouts and sign-outs go to the authentication log.
        Event::subscribe(RecordAuthenticationEvent::class);
    }

    /**
     * Named abilities checked with the `can:` route middleware or Gate::allows(). They sit
     * on top of the role middleware and the per-model policies (MenuItemPolicy,
     * RoiRecordPolicy): only administrators may read the audit trails or export reports.
     */
    private function configureGates(): void
    {
        Gate::define('view-audit-logs', fn (User $user): bool => $user->isAdmin() && $user->status === AccountStatus::Approved);
        Gate::define('export-reports', fn (User $user): bool => $user->isAdmin() && $user->status === AccountStatus::Approved);
    }

    /**
     * The policy for every NEW password: registration, admin-created owner accounts,
     * password changes and the administrator's account (Password::defaults()).
     *
     * Sign-in never applies it, so existing accounts keep working with their current
     * passwords. Hashing stays bcrypt (BCRYPT_ROUNDS): switching the driver would make
     * existing bcrypt hashes fail verification.
     *
     * uncompromised() sends only the first 5 characters of the password's SHA-1 hash to
     * the Have I Been Pwned range API (k-anonymity), never the password itself.
     */
    private function configurePasswordPolicy(): void
    {
        Password::defaults(function (): Password {
            $rule = Password::min(12)
                ->max(72)
                ->letters()
                ->mixedCase()
                ->numbers()
                ->symbols()
                ->rules([new NotCommonPassword]);

            return config('dineai.passwords.check_compromised') ? $rule->uncompromised() : $rule;
        });
    }
}
