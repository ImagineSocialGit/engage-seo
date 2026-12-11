<?php

namespace App\Providers;

use App\Console\Commands\AuditSeoMigrationCommand;
use App\Console\Commands\InspectSeoDeploymentPlanCommand;
use App\Console\Commands\BootstrapClientCommand;
use App\Console\Commands\ExportEditorialSnapshotCommand;
use App\Console\Commands\ImportEditorialSnapshotCommand;
use App\Console\Commands\InspectSeoCredentialRecipientCommand;
use App\Console\Commands\InspectSeoCredentialInstallationCommand;
use App\Console\Commands\InspectSeoCredentialRuntimeCommand;
use App\Support\Deployment\Credentials\SeoCredentialRuntimeProbe;
use App\Support\Deployment\SeoDeploymentPlanRegistry;
use App\Support\HumanVerification\TurnstileConfiguration;
use App\Console\Commands\ValidateEditorialSnapshotCommand;
use App\Console\Commands\ValidateSetupCommand;
use App\Support\Clients\ClientBootstrapRegistry;
use App\Support\Clients\ClientBootstrapService;
use App\Support\Clients\ClientConfigLoader;
use App\Support\Clients\ClientPackageLoader;
use App\Support\Deployment\Credentials\SeoCredentialRecipientInspector;
use App\Support\Deployment\Credentials\SeoCredentialInstallationContract;
use App\Support\Deployment\Credentials\SeoCredentialInstallationRegistry;
use App\Support\Deployment\Credentials\SeoSelectedCredentialEnvironment;
use App\Support\Editorial\EditorialPromotionPolicy;
use App\Support\Editorial\EditorialPromotionRegistry;
use App\Support\Editorial\EditorialPromotionService;
use App\Support\Editorial\EditorialSnapshotCodec;
use App\Support\Features\FeatureManager;
use App\Support\Pages\PageMetaResolver;
use App\Support\Pages\PageRepository;
use App\Support\Sections\SectionManager;
use App\Support\Seo\Migration\LegacyUrlInventoryRepository;
use App\Support\Seo\Migration\SeoMigrationAuditor;
use App\Support\Seo\PageBreadcrumbStructuredDataContributor;
use App\Support\Seo\PageFaqStructuredDataContributor;
use App\Support\Seo\PagePersonStructuredDataContributor;
use App\Support\Seo\RedirectRepository;
use App\Support\Seo\SeoExtensionRegistry;
use App\Support\Seo\SeoIndexingPolicy;
use App\Support\Seo\SitemapBuilder;
use App\Support\Seo\SiteOrganizationStructuredDataContributor;
use App\Support\Seo\StructuredDataResolver;
use App\Support\SetupValidation\ClientSetupValidator;
use App\Support\SetupValidation\SetupValidationRegistry;
use App\Support\Site\SitePeopleResolver;
use App\Support\Site\SitePresentationResolver;
use App\Support\Verticals\VerticalManager;
use App\Support\Views\ClientViewNamespaceRegistrar;
use App\Support\Views\PageViewResolver;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ClientBootstrapRegistry::class);
        $this->app->singleton(ClientBootstrapService::class);
        $this->app->singleton(ClientConfigLoader::class);
        $this->app->singleton(ClientPackageLoader::class);
        $this->app->singleton(SeoCredentialRecipientInspector::class);
        $this->app->singleton(SeoCredentialInstallationRegistry::class);
        $this->app->singleton(SeoCredentialRuntimeProbe::class);
        $this->app->singleton(SeoDeploymentPlanRegistry::class);
        TurnstileConfiguration::declare($this->app->make(SeoDeploymentPlanRegistry::class));
        $this->app->singleton(SeoCredentialInstallationContract::class);
        $this->app->singleton(SeoSelectedCredentialEnvironment::class);
        $this->app->singleton(VerticalManager::class);
        $this->app->singleton(FeatureManager::class);
        $this->app->singleton(SeoExtensionRegistry::class);
        $this->app->singleton(SeoIndexingPolicy::class);
        $this->app->singleton(RedirectRepository::class);
        $this->app->singleton(LegacyUrlInventoryRepository::class);
        $this->app->singleton(SeoMigrationAuditor::class);
        $this->app->singleton(PageMetaResolver::class);
        $this->app->singleton(PageRepository::class);
        $this->app->singleton(SitemapBuilder::class);
        $this->app->singleton(StructuredDataResolver::class);
        $this->app->singleton(SectionManager::class);
        $this->app->singleton(SitePeopleResolver::class);
        $this->app->singleton(SitePresentationResolver::class);
        $this->app->singleton(SiteOrganizationStructuredDataContributor::class);
        $this->app->singleton(PagePersonStructuredDataContributor::class);
        $this->app->singleton(PageBreadcrumbStructuredDataContributor::class);
        $this->app->singleton(PageFaqStructuredDataContributor::class);
        $this->app->singleton(ClientViewNamespaceRegistrar::class);
        $this->app->singleton(PageViewResolver::class);
        $this->app->singleton(SetupValidationRegistry::class);
        $this->app->singleton(ClientSetupValidator::class);
        $this->app->singleton(EditorialPromotionRegistry::class);
        $this->app->singleton(EditorialSnapshotCodec::class);
        $this->app->singleton(EditorialPromotionPolicy::class);
        $this->app->singleton(EditorialPromotionService::class);

        $packages = $this->app->make(ClientPackageLoader::class);
        $packages->loadAutoloader();

        $this->app->make(ClientConfigLoader::class)->load();

        $packages->registerProviders();

        $features = $this->app->make(FeatureManager::class);

        $features->assertValid();
        $features->registerProviders();
    }

    public function boot(
        ClientViewNamespaceRegistrar $clientViews,
        SeoExtensionRegistry $seo,
    ): void {
        $clientViews->register();

        $seo->registerStructuredDataContributor(
            SiteOrganizationStructuredDataContributor::class
        );
        $seo->registerStructuredDataContributor(
            PagePersonStructuredDataContributor::class
        );
        $seo->registerStructuredDataContributor(
            PageBreadcrumbStructuredDataContributor::class
        );
        $seo->registerStructuredDataContributor(
            PageFaqStructuredDataContributor::class
        );

        if ($this->app->runningInConsole()) {
            $this->commands([
                AuditSeoMigrationCommand::class,
                BootstrapClientCommand::class,
                ExportEditorialSnapshotCommand::class,
                ImportEditorialSnapshotCommand::class,
                ValidateEditorialSnapshotCommand::class,
                ValidateSetupCommand::class,
                InspectSeoCredentialRecipientCommand::class,
                InspectSeoCredentialInstallationCommand::class,
                InspectSeoCredentialRuntimeCommand::class,
                InspectSeoDeploymentPlanCommand::class,
            ]);
        }
    }
}