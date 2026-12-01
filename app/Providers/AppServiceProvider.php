<?php

namespace App\Providers;

use App\Agent\Providers\AiProvider;
use App\Agent\Providers\RoutingAiProvider;
use App\Agent\Runtime\DisabledTurnProcessor;
use App\Agent\Runtime\TurnProcessor;
use App\Domain\Conversations\GeminiVoiceTranscriber;
use App\Domain\Conversations\TurnScheduler;
use App\Domain\Conversations\TurnSchedulerHook;
use App\Domain\Conversations\VoiceTranscriber;
use App\Domain\Documents\GoogleVisionOcr;
use App\Domain\Documents\OcrProvider;
use App\Models\InstallmentRequest;
use App\Models\InstallmentSystem;
use App\Models\Machine;
use App\Models\RequirementField;
use App\Observers\InstallmentRequestObserver;
use App\Observers\InstallmentSystemObserver;
use App\Observers\MachineObserver;
use App\Observers\RequirementFieldObserver;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // site(), site_url()... for the website views. Loaded here rather than
        // through composer "files" because deploy.sh never re-runs composer.
        require_once app_path('helpers.php');

        // picks Gemini or OpenAI by the model name
        $this->app->bind(AiProvider::class, RoutingAiProvider::class);
        $this->app->bind(VoiceTranscriber::class, \App\Domain\Conversations\OpenAiVoiceTranscriber::class);
        $this->app->bind(OcrProvider::class, GoogleVisionOcr::class);
        $this->app->bind(TurnSchedulerHook::class, TurnScheduler::class);
        $this->app->bind(TurnProcessor::class, function ($app) {
            return config('agent.enabled')
                ? $app->make(\App\Agent\Runtime\AgentTurnProcessor::class)
                : $app->make(DisabledTurnProcessor::class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Owner 2026-12-01: anything done through «عصفورة» says so in every log - «فلان بواسطة عصفورة»
        \Spatie\Activitylog\Models\Activity::creating(function ($activity) {
            if (\App\Models\InstallmentRequest::$via) {
                $activity->properties = collect($activity->properties)->put('via', \App\Models\InstallmentRequest::$via);
            }
        });

        // Owner 2026-11-26: every employee action reaches the owners («الحق! فلان نقل طلب لفلان»)
        \Spatie\Activitylog\Models\Activity::created(function ($activity) {
            try {
                \App\Domain\Asfoora\ActionAlerts::handle($activity);
            } catch (\Throwable $e) {
                report($e);
            }
        });

        // Separate budgets: autosaves/polling must never exhaust image uploads.
        \Illuminate\Support\Facades\RateLimiter::for('form-activity', fn ($request) =>
            \Illuminate\Cache\RateLimiting\Limit::perMinute(240)->by('form-activity:'.hash('sha256', (string) $request->route('token')).':'.$request->ip()));
        \Illuminate\Support\Facades\RateLimiter::for('form-uploads', fn ($request) =>
            \Illuminate\Cache\RateLimiting\Limit::perMinute(30)->by('form-uploads:'.hash('sha256', (string) $request->route('token')).':'.$request->ip()));

        // The sidebar follows the layout the owner set on the dashboard settings page.
        $this->app->scoped(\Filament\Navigation\NavigationManager::class, fn () => new \App\Filament\Support\LayoutNavigationManager);

        \App\Domain\Settings\AgentSettings::apply();

        InstallmentRequest::observe(InstallmentRequestObserver::class);
        Machine::observe(MachineObserver::class);
        RequirementField::observe(RequirementFieldObserver::class);
        InstallmentSystem::observe(InstallmentSystemObserver::class);
    }
}
