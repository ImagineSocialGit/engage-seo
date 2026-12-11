<?php

namespace Tests\Feature\Deployment;

use App\Console\Commands\InspectSeoCredentialRuntimeCommand;
use App\Features\Forms\FormsServiceProvider;
use App\Support\Clients\ClientEnvironmentDefinition;
use App\Support\Deployment\Credentials\SeoCredentialInstallationRegistry;
use App\Support\Deployment\Credentials\SeoCredentialInstallationContract;
use App\Support\Deployment\Credentials\SeoCredentialRuntimeProbe;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

final class SeoCredentialRuntimeCommandTest extends TestCase
{
    public function test_probe_and_console_command_are_registered(): void
    {
        self::assertInstanceOf(SeoCredentialRuntimeProbe::class, app(SeoCredentialRuntimeProbe::class));
        self::assertInstanceOf(InspectSeoCredentialRuntimeCommand::class,
            Artisan::all()['engage:credential-runtime:inspect'] ?? null);
    }

    public function test_selected_native_forms_binding_is_discovered_and_proves_actual_consumer(): void
    {
        $secret = str_repeat('A', 64);
        $origin = 'http://webhooks.core.test';
        $caller = 'fixture-seo';
        config()->set('site_forms.bindings', ['inquiry' => ['enabled' => true]]);
        config()->set('engage_core.base_url', $origin);
        config()->set('engage_core.client_key', $caller);
        config()->set('engage_core.signing_secret', $secret);
        $this->app->register(FormsServiceProvider::class);
        $definition = app(SeoCredentialInstallationRegistry::class)->find('forms.external_intake');
        self::assertNotNull($definition);
        $runtime = [
            'client_key' => $caller,
            'environment' => 'local',
            'site_origin' => 'http://fixture-seo.test',
            'client_environment_keys' => ClientEnvironmentDefinition::clientOwnedKeys(),
            'binding' => config($definition->configurationPath),
        ];
        $probe = app(SeoCredentialRuntimeProbe::class);
        $inventory = $probe->inventory($runtime);
        self::assertCount(1, $inventory['bindings']);
        $row = $inventory['bindings'][0];
        self::assertSame('forms.external_intake', $row['purpose']);
        $persisted = [
            $row['identity_environment_key'] => $caller,
            $row['secret_environment_key'] => $secret,
            $row['origin_environment_key'] => $origin,
        ];
        $nonce = str_repeat('b', 64);
        $report = $probe->prove($row['purpose'], $caller, $nonce, $runtime, $persisted);
        $canonical = implode("\n", ['engage-internal-runtime-v1', $nonce, 'seo', $caller,
            'local', 'forms.external_intake', 'core', $caller, $runtime['site_origin'], $origin]);
        self::assertSame(hash_hmac('sha256', $canonical, $secret), $report['proof']);
        self::assertStringNotContainsString($secret, json_encode($report, JSON_THROW_ON_ERROR));
        // The proof must not use an alias that is ignored by the real Forms consumer.
        $runtime['binding']['client_id'] = $caller;
        $runtime['binding']['client_key'] = 'another-caller';
        $installation = app(SeoCredentialInstallationContract::class)->inspect(
            $row['purpose'], $caller, $caller, 'local', $runtime['site_origin'], $origin,
            $runtime, $persisted,
        );
        self::assertSame('blocked', $installation['status']);
    }

    public function test_disabled_native_forms_binding_is_not_discovered(): void
    {
        config()->set('site_forms.bindings', ['inquiry' => ['enabled' => false]]);
        $this->app->register(FormsServiceProvider::class);
        $report = app(SeoCredentialRuntimeProbe::class)->inventory([
            'client_key' => 'fixture-seo', 'environment' => 'local',
            'site_origin' => 'http://fixture-seo.test',
            'client_environment_keys' => ClientEnvironmentDefinition::clientOwnedKeys(),
        ]);
        self::assertSame([], $report['bindings']);
    }

    public function test_malformed_native_form_binding_is_a_failed_owner_declaration(): void
    {
        config()->set('site_forms.bindings', ['inquiry' => ['enabled' => 'yes']]);
        $this->app->register(FormsServiceProvider::class);
        $definition = app(SeoCredentialInstallationRegistry::class)->find('forms.external_intake');
        self::assertNotNull($definition);
        self::assertFalse($definition->selectionValid);
        $this->expectException(\App\Support\Deployment\Credentials\SeoCredentialRuntimeFailure::class);
        app(SeoCredentialRuntimeProbe::class)->inventory([
            'client_key' => 'fixture-seo', 'environment' => 'local',
            'site_origin' => 'http://fixture-seo.test',
            'client_environment_keys' => ClientEnvironmentDefinition::clientOwnedKeys(),
        ]);
    }

    public function test_wrong_selected_client_returns_redacted_failure_without_proof(): void
    {
        $code = Artisan::call('engage:credential-runtime:inspect', [
            '--inventory' => true,
            '--expected-client' => '../unselected-client',
            '--expected-environment' => 'local',
        ]);
        $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $code);
        self::assertSame('blocked', $report['status']);
        self::assertSame('target_selection', $report['phase']);
        self::assertSame(['runtime_target_identity_mismatch'], $report['findings']);
        self::assertArrayNotHasKey('proof', $report);
        self::assertFalse($report['writes_allowed']);
    }
}
