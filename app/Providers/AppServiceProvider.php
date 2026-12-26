<?php

namespace App\Providers;

use App\Ai\Agents\PortfolioAssistant;
use App\Console\ServePortfolio;
use App\Models\User;
use App\Services\ChatbotExecutionContext;
use App\Services\ChatbotPerformance;
use App\Services\EmailVerificationService;
use App\Services\PublicScientificMetricProfileSource;
use App\Services\ScientificMetricProfileSource;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Console\ServeCommand;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Events\ToolInvoked;
use Psr\Http\Message\RequestInterface;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->extend(ServeCommand::class, static fn (): ServePortfolio => new ServePortfolio);
        $this->app->scoped(ChatbotExecutionContext::class);
        $this->app->scoped(ChatbotPerformance::class);
        $this->app->bind(
            ScientificMetricProfileSource::class,
            PublicScientificMetricProfileSource::class,
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Http::globalMiddleware(static fn (callable $next): Closure => static fn (RequestInterface $request, array $options): PromiseInterface => $next($request, app(ChatbotExecutionContext::class)->limitHttpOptions($options)));

        if ($this->app->environment('local', 'testing') && config('portfolio.chatbot.performance')) {
            Event::listen(QueryExecuted::class, static fn (QueryExecuted $event) => app(ChatbotPerformance::class)
                ->record('sql_queries', 'sql_ms', $event->time));
            Event::listen(RequestSending::class, static fn (RequestSending $event) => app(ChatbotPerformance::class)
                ->geminiSending($event->request->url()));
            Event::listen([ResponseReceived::class, ConnectionFailed::class], static fn (ResponseReceived|ConnectionFailed $event) => app(ChatbotPerformance::class)
                ->geminiReceived($event->request->url()));
            Event::listen(ToolInvoked::class, static function (ToolInvoked $event): void {
                if ($event->agent instanceof PortfolioAssistant) {
                    app(ChatbotPerformance::class)->record('tools', 'tools_ms', $event->time);
                }
            });
        }

        Event::listen(
            'portfolio.user.registered',
            function (User $user) {

                try {
                    app(EmailVerificationService::class)
                        ->send($user);

                    session()->flash(
                        'status',
                        'Verification code has been sent.'
                    );
                } catch (ValidationException $e) {

                    session()->flash(
                        'status',
                        $e->errors()['code'][0]
                    );
                }
            }
        );
        Gate::define(
            'manage-users',
            fn (User $user) => $user->role === 'admin'
                && $user->is_active
                && $user->hasVerifiedEmail()
        );
        Gate::define(
            'moderate-students',
            fn (User $user) => $user->role === 'admin'
                && $user->is_active
                && $user->hasVerifiedEmail()
        );

        RateLimiter::for('portfolio-chatbot', static fn (Request $request): array => [
            Limit::perMinute(6)->by('session:'.$request->session()->getId()),
            Limit::perMinute(20)->by('ip:'.$request->ip()),
        ]);

        RateLimiter::for('portfolio-chatbot-poll', static fn (Request $request): array => [
            Limit::perMinute(180)->by('session:'.$request->session()->getId()),
            Limit::perMinute(600)->by('ip:'.$request->ip()),
        ]);

        RateLimiter::for('contact-form', function (Request $request) {
            return Limit::perMinutes(10, 2)
                ->by($request->ip());
        });

        RateLimiter::for('evaluation-form', function (Request $request) {
            return Limit::perMinutes(10, 2)
                ->by($request->ip());
        });

        RateLimiter::for('admin-publication-extraction', function (Request $request) {
            return Limit::perMinutes(1, 10)
                ->by('publication-extraction:'.($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        RateLimiter::for('admin-form-autofill', function (Request $request) {
            return Limit::perMinutes(1, 10)
                ->by('form-autofill:'.($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });

        RateLimiter::for('admin-scientific-metrics-update', function (Request $request) {
            return Limit::perMinutes(1, 5)
                ->by('scientific-metrics:'.($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });
    }
}
