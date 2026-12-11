<?php

namespace Tests\Feature\Deployment;

use App\Console\Commands\InspectSeoCredentialRecipientCommand;
use App\Features\Forms\FormsServiceProvider;
use App\Support\Deployment\Credentials\SeoCredentialInstallationRegistry;
use App\Support\Deployment\Credentials\SeoInternalCredentialDefinition;
use App\Support\Deployment\Credentials\SeoCredentialRecipientInspector;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

final class SeoCredentialRecipientCommandRegistrationTest extends TestCase
{
    public function test_read_only_seo_recipient_inspection_is_registered(): void
    {
        $this->assertInstanceOf(
            SeoCredentialRecipientInspector::class,
            app(SeoCredentialRecipientInspector::class),
        );

        $commands = app(Kernel::class)->all();
        $this->assertArrayHasKey('engage:credential-recipient:inspect', $commands);
        $this->assertInstanceOf(
            InspectSeoCredentialRecipientCommand::class,
            $commands['engage:credential-recipient:inspect'],
        );
    }

    public function test_command_inspects_registered_forms_without_reading_unrelated_donation_configuration(): void
    {
        $client = 'credential-recipient-test-'.bin2hex(random_bytes(8));
        $directory = base_path('client/'.$client);
        $this->assertTrue(mkdir($directory.'/config', 0700, true));
        try {
            $this->app->detectEnvironment(static fn (): string => 'local');
            config()->set('client.key', $client);
            config()->set('app.url', 'http://fixture-seo.test');
            config()->set('site_forms.bindings', ['inquiry' => ['enabled' => true]]);
            config()->set('site_donations.enabled', ['invalid']);
            config()->set('seo_nonprofit.core_donations', 'not a binding');
            config()->set('engage_core.client_key', null);
            config()->set('engage_core.signing_secret', null);
            config()->set('engage_core.base_url', null);
            $this->app->register(FormsServiceProvider::class);
            app(SeoCredentialInstallationRegistry::class)->register(new SeoInternalCredentialDefinition(
                'donations.external_checkout', 'nonprofit', 'core', false,
                'seo_nonprofit.core_donations', 'ENGAGE_SEO_CORE_DONATIONS_CLIENT_ID',
                'ENGAGE_SEO_CORE_DONATIONS_SIGNING_SECRET', 'ENGAGE_SEO_CORE_DONATIONS_URL',
                selectionValid: false,
            ));
            $path = $directory.'/.env';
            $bytes = "APP_URL=http://fixture-seo.test\n";
            file_put_contents($path, $bytes);
            chmod($path, 0600);
            $args = [
                'purpose' => 'forms.external_intake', '--caller-id' => $client,
                '--source-origin' => 'http://fixture-seo.test', '--core-origin' => 'http://webhooks.core.test',
                '--expected-client' => $client, '--expected-environment' => 'local',
            ];
            self::assertSame(0, Artisan::call('engage:credential-recipient:inspect', $args));
            $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('needs_provisioning', $report['status']);
            self::assertSame([], $report['findings']);
            self::assertFalse($report['writes_allowed']);
            self::assertSame(1, Artisan::call('engage:credential-recipient:inspect', [
                ...$args, 'purpose' => 'donations.external_checkout',
            ]));
            $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('blocked', $report['status']);
            self::assertContains('owner_capability_selection_invalid', $report['findings']);
            self::assertSame($bytes, file_get_contents($path));
            self::assertSame(0600, fileperms($path) & 0777);
        } finally {
            $this->app['files']->deleteDirectory($directory);
        }
    }

}
