<?php

namespace App\Console\Commands;

use App\Support\Clients\ClientEnvironmentDefinition;
use App\Support\Deployment\Credentials\SeoCredentialInstallationRegistry;
use App\Support\Deployment\Credentials\SeoCredentialRecipientInspector;
use App\Support\Deployment\Credentials\SeoCredentialRuntimeFailure;
use App\Support\Deployment\Credentials\SeoSelectedCredentialEnvironment;
use Illuminate\Console\Command;
use Throwable;

/** Internal, read-only selected SEO client evidence for signing-pair review. */
final class InspectSeoCredentialRecipientCommand extends Command
{
    protected $signature = 'engage:credential-recipient:inspect
        {purpose : First-party pairing purpose}
        {--caller-id= : Proposed stable caller identity}
        {--source-origin= : Expected SEO public origin}
        {--core-origin= : Expected Core webhook origin}
        {--expected-client= : Expected selected SEO client key}
        {--expected-environment= : Expected environment}';

    protected $description = 'Inspect selected SEO signing-credential readiness without issuing or reading out secrets.';

    public function handle(
        SeoCredentialRecipientInspector $inspector,
        SeoCredentialInstallationRegistry $registry,
        SeoSelectedCredentialEnvironment $environment,
    ): int {
        $stage = 'target_selection';
        try {
            $client = (string) $this->option('expected-client');
            if (preg_match('/\A[a-z][a-z0-9_-]{0,127}\z/D', $client) !== 1
                || config('client.key') !== $client
                || app()->environment() !== $this->option('expected-environment')
                || ! in_array(app()->environment(), ['local', 'staging', 'production'], true)
            ) {
                throw new SeoCredentialRuntimeFailure('runtime_target_identity_mismatch');
            }
            $stage = 'selected_environment';
            $persisted = $environment->read(base_path(), $client);
            $definition = $registry->find((string) $this->argument('purpose'));
            $stage = 'recipient_inspection';
            $result = $inspector->inspect(
                purpose: (string) $this->argument('purpose'),
                callerId: (string) $this->option('caller-id'),
                expectedClient: (string) $this->option('expected-client'),
                expectedEnvironment: (string) $this->option('expected-environment'),
                expectedSourceOrigin: (string) $this->option('source-origin'),
                expectedCoreOrigin: (string) $this->option('core-origin'),
                runtime: [
                    'client_key' => config('client.key'),
                    'environment' => app()->environment(),
                    'site_origin' => config('app.url'),
                    'client_environment_keys' => ClientEnvironmentDefinition::clientOwnedKeys(
                        base_path('client/'.$client),
                    ),
                    'binding' => $definition === null ? null : config($definition->configurationPath),
                ],
                persisted: $persisted,
            );
        } catch (Throwable $error) {
            $this->line((string) json_encode([
                'schema' => 1,
                'platform' => 'seo',
                'status' => 'blocked',
                'phase' => $stage,
                'findings' => [SeoCredentialRuntimeFailure::finding($error, $stage)],
                'issuance_allowed' => false,
                'writes_allowed' => false,
            ], JSON_THROW_ON_ERROR));

            return self::FAILURE;
        }

        $this->line((string) json_encode(
            $result,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));

        return $result['status'] === 'blocked' ? self::FAILURE : self::SUCCESS;
    }
}
