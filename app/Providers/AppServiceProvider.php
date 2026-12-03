<?php

namespace App\Providers;

use App\Models\Account;
use App\Models\Document;
use App\Models\DocumentSection;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\Entity;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeProfile;
use App\Models\KnowledgeTopic;
use App\Models\User;
use App\Services\Knowledge\Ai\AiGateway;
use App\Services\Knowledge\Ai\Batch\BatchRunner;
use App\Services\Knowledge\Ai\Batch\OpenAiBatchRunner;
use App\Services\Knowledge\Ai\PromptCache;
use App\Services\Knowledge\Extraction\ExternalTool;
use App\Services\Knowledge\Extraction\ImageReader;
use App\Services\Knowledge\Extraction\LlmImageReader;
use App\Services\Knowledge\Extraction\LlmScannedPageReader;
use App\Services\Knowledge\Extraction\NullImageReader;
use App\Services\Knowledge\Extraction\NullScannedPageReader;
use App\Services\Knowledge\Extraction\OcrScannedPageReader;
use App\Services\Knowledge\Extraction\ScannedPageReader;
use App\Services\Knowledge\Search\HybridKnowledgeSearch;
use App\Services\Knowledge\Search\KnowledgeSearch;
use App\Services\Runs\CurrentRun;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\DevCommands;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Scoped rather than singleton: the queue worker forgets scoped instances
        // between jobs, so a job can never inherit the previous job's account.
        $this->app->scoped(TenantContext::class);
        $this->app->scoped(CurrentRun::class);

        $this->app->bind(KnowledgeSearch::class, HybridKnowledgeSearch::class);
        $this->app->bind(BatchRunner::class, OpenAiBatchRunner::class);

        // Scanned pages go to the LLM only when a provider is configured, and
        // with OCR turned on only the ones Tesseract could not read as text.
        $this->app->bind(ScannedPageReader::class, function ($app) {
            $llm = $app->make(AiGateway::class)->enabled() ? $app->make(LlmScannedPageReader::class) : new NullScannedPageReader;

            return config('knowledge.extraction.ocr') === 'tesseract'
                ? new OcrScannedPageReader($app->make(ExternalTool::class), $llm)
                : $llm;
        });

        // So do images: without a provider they cannot be read at all.
        $this->app->bind(ImageReader::class, fn ($app) => $app->make(AiGateway::class)->enabled()
            ? $app->make(LlmImageReader::class)
            : new NullImageReader);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->registerDevCommands();

        // Requests the laravel/ai package sends to OpenAI get their cache
        // breakpoints here: it has no way to set them itself.
        Http::globalRequestMiddleware(PromptCache::middleware(...));
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        // Short, stable names in *_type columns instead of class names, so a
        // renamed class never orphans knowledge rows.
        Relation::enforceMorphMap([
            'account' => Account::class,
            'user' => User::class,
            'email' => Email::class,
            'document' => Document::class,
            'entity' => Entity::class,
            'document_version' => DocumentVersion::class,
            'document_section' => DocumentSection::class,
            'knowledge_fact' => KnowledgeFact::class,
            'knowledge_profile' => KnowledgeProfile::class,
            'knowledge_topic' => KnowledgeTopic::class,
        ]);

        // Local tunnels (ngrok) sit in front of the app; trust them so URLs keep
        // their https scheme. Set here rather than in bootstrap/app.php, where
        // config is not loaded yet.
        if (app()->environment('local')) {
            TrustProxies::at('*');
        }

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    protected function registerDevCommands(): void
    {
        if (! app()->runningInConsole()) {
            return;
        }

        DevCommands::artisan('schedule:work', 'schedule');

        // Live updates. With REVERB_HOST set to the site's own host, Reverb
        // serves wss with the site's Herd or Valet certificate.
        if (config('broadcasting.default') === 'reverb') {
            DevCommands::artisan('reverb:start', 'reverb');
        }

        $domain = config('services.ngrok.domain');

        if (! is_string($domain) || $domain === '') {
            return;
        }

        $port = config('services.ngrok.port');

        DevCommands::register(
            sprintf('ngrok http %d --url=%s --log=stdout', $port, $domain),
            'ngrok',
        )->green();
    }
}
