<?php

namespace App\Features\Forms;

use App\Integrations\EngageCore\Contracts\EngageCoreFormsClient;
use App\Support\Deployment\SeoDeploymentPlanRegistry;
use App\Support\HumanVerification\TurnstileConfiguration;
use App\Support\Deployment\Credentials\SeoCredentialInstallationRegistry;
use App\Support\Deployment\Credentials\SeoInternalCredentialDefinition;
use App\Integrations\EngageCore\Services\CachedEngageCoreFormsClient;
use App\Integrations\EngageCore\Services\HttpEngageCoreFormsClient;
use Illuminate\Cache\CacheManager;
use Illuminate\Support\ServiceProvider;

final class FormsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(
            EngageCoreFormsClient::class,
            fn ($app): EngageCoreFormsClient => new CachedEngageCoreFormsClient(
                client: $app->make(HttpEngageCoreFormsClient::class),
                cache: $app->make(CacheManager::class),
            ),
        );
    }

    public function boot(): void
    {
        // Loaded only when this feature is enabled by the selected SEO client.
        $formBindings = config('site_forms.bindings', []);
        $selectionValid = is_array($formBindings);
        $formsEnabled = false;
        foreach (is_array($formBindings) ? $formBindings : [] as $key => $binding) {
            if (! is_string($key) || ! is_array($binding)
                || ! is_bool($binding['enabled'] ?? false)
            ) {
                $selectionValid = false;
                continue;
            }
            if (($binding['enabled'] ?? false) === true) {
                $formsEnabled = true;
                if (preg_match('/\A[a-z][a-z0-9_]*\z/D', $key) !== 1) {
                    $selectionValid = false;
                }
            }
        }
        $this->app->make(SeoCredentialInstallationRegistry::class)->register(
            new SeoInternalCredentialDefinition(
                purpose: 'forms.external_intake',
                owner: 'forms',
                destinationPlatform: 'core',
                selected: $formsEnabled,
                configurationPath: 'engage_core',
                identityKey: 'ENGAGE_SEO_CORE_FORMS_CLIENT_ID',
                secretKey: 'ENGAGE_SEO_CORE_FORMS_SIGNING_SECRET',
                originKey: 'ENGAGE_SEO_CORE_FORMS_URL',
                identityField: 'client_key',
                selectionValid: $selectionValid,
            ),
        );
        $this->app->make(SeoDeploymentPlanRegistry::class)->register(
            self::class, 'forms',
            $formsEnabled ? [
                ['key' => 'ENGAGE_SEO_CORE_FORMS_URL', 'secret' => false],
                ['key' => 'ENGAGE_SEO_CORE_FORMS_CLIENT_ID', 'secret' => false],
                ['key' => 'ENGAGE_SEO_CORE_FORMS_SIGNING_SECRET', 'secret' => true],
            ] : [],
            $formsEnabled ? ['forms.external_intake_setup'] : [],
            $formsEnabled ? ['forms.external_metadata_get', 'forms.external_submission_post'] : [],
            $formsEnabled ? ['forms.provider_route_check', 'forms.cross_platform_signing_check'] : [],
            sharedProviders: $formsEnabled ? [TurnstileConfiguration::class] : [],
        );
        $this->loadRoutesFrom(__DIR__.'/../../../routes/site-forms.php');
    }
}