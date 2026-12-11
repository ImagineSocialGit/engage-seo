<?php

namespace Tests\Unit\Deployment;

use App\Support\Deployment\Credentials\SeoCredentialInstallationContract;
use App\Support\Deployment\Credentials\SeoCredentialInstallationRegistry;
use App\Support\Deployment\Credentials\SeoCredentialRecipientInspector;
use App\Support\Deployment\Credentials\SeoCredentialRuntimeFailure;
use App\Support\Deployment\Credentials\SeoCredentialRuntimeProbe;
use App\Support\Deployment\Credentials\SeoInternalCredentialDefinition;
use PHPUnit\Framework\TestCase;

final class SeoCredentialRecipientInspectorTest extends TestCase
{
    private const FORMS = 'forms.external_intake';
    private const DONATIONS = 'donations.external_checkout';
    private const SOURCE = 'http://fixture-seo.test';
    private const DESTINATION = 'http://webhooks.core.test';

    private function definition(string $purpose, bool $selected, bool $valid = true): SeoInternalCredentialDefinition
    {
        $forms = $purpose === self::FORMS;
        $prefix = 'ENGAGE_SEO_CORE_'.($forms ? 'FORMS' : 'DONATIONS');
        return new SeoInternalCredentialDefinition(
            purpose: $purpose,
            owner: $forms ? 'forms' : 'nonprofit',
            destinationPlatform: 'core',
            selected: $selected,
            configurationPath: $forms ? 'engage_core' : 'seo_nonprofit.core_donations',
            identityKey: $prefix.'_CLIENT_ID',
            secretKey: $prefix.'_SIGNING_SECRET',
            originKey: $prefix.'_URL',
            identityField: $forms ? 'client_key' : 'client_id',
            selectionValid: $valid,
        );
    }

    private function runtime(SeoInternalCredentialDefinition $definition, array $binding = []): array
    {
        return [
            'client_key' => 'fixture-seo', 'environment' => 'local', 'site_origin' => self::SOURCE,
            'client_environment_keys' => [$definition->identityKey, $definition->secretKey, $definition->originKey],
            'binding' => $binding,
        ];
    }

    private function inspect(SeoCredentialInstallationRegistry $registry, string $purpose, array $runtime, array $persisted = []): array
    {
        return (new SeoCredentialRecipientInspector(new SeoCredentialInstallationContract($registry)))->inspect(
            $purpose, 'seo_caller', 'fixture-seo', 'local', self::SOURCE, self::DESTINATION, $runtime, $persisted,
        );
    }

    public function test_each_registered_capability_is_independent_of_the_other(): void
    {
        foreach ([self::FORMS, self::DONATIONS] as $purpose) {
            $peer = $purpose === self::FORMS ? self::DONATIONS : self::FORMS;
            foreach ([null, false, true] as $peerSelected) {
                foreach ([false, true] as $selected) {
                    $registry = new SeoCredentialInstallationRegistry();
                    $definition = $this->definition($purpose, $selected);
                    $registry->register($definition);
                    if ($peerSelected !== null) {
                        $registry->register($this->definition($peer, $peerSelected));
                    }
                    $result = $this->inspect($registry, $purpose, $this->runtime($definition));
                    self::assertSame($selected ? 'needs_provisioning' : 'not_required', $result['status']);
                    self::assertSame($selected, $result['capability_selected']);
                    self::assertFalse($result['issuance_allowed']);
                    self::assertFalse($result['writes_allowed']);
                }
            }
        }
    }

    public function test_invalid_peer_selection_does_not_poison_the_requested_capability(): void
    {
        foreach ([self::FORMS, self::DONATIONS] as $purpose) {
            $peer = $purpose === self::FORMS ? self::DONATIONS : self::FORMS;
            $registry = new SeoCredentialInstallationRegistry();
            $definition = $this->definition($purpose, true);
            $invalid = $this->definition($peer, false, false);
            $registry->register($definition);
            $registry->register($invalid);
            $runtime = $this->runtime($definition);
            self::assertSame('needs_provisioning', $this->inspect($registry, $purpose, $runtime)['status']);
            $result = $this->inspect($registry, $peer, $this->runtime($invalid));
            self::assertSame('blocked', $result['status']);
            self::assertContains('owner_capability_selection_invalid', $result['findings']);
            // Whole-runtime inventory is intentionally stricter than a single-owner inspection.
            $probe = new SeoCredentialRuntimeProbe($registry, new SeoCredentialInstallationContract($registry));
            try {
                $probe->inventory($runtime);
                self::fail('An invalid registered capability must not disappear from deployment discovery.');
            } catch (SeoCredentialRuntimeFailure $failure) {
                self::assertSame('runtime_capability_selection_invalid', $failure->reason);
            }
        }
    }

    public function test_real_identity_field_is_used_for_each_owner(): void
    {
        foreach ([self::FORMS, self::DONATIONS] as $purpose) {
            $registry = new SeoCredentialInstallationRegistry();
            $definition = $this->definition($purpose, true);
            $registry->register($definition);
            $secret = str_repeat('S', 64);
            $persisted = [$definition->identityKey => 'seo_caller', $definition->secretKey => $secret,
                $definition->originKey => self::DESTINATION];
            $binding = [$definition->identityField => 'seo_caller', 'signing_secret' => $secret,
                'base_url' => self::DESTINATION];
            $runtime = $this->runtime($definition, $binding);
            $result = $this->inspect($registry, $purpose, $runtime, $persisted);
            self::assertSame('configured_unverified', $result['status']);
            self::assertTrue($result['recipient_identity_present']);
            self::assertTrue($result['recipient_secret_present']);
            self::assertTrue($result['core_origin_match']);
            foreach (['peer_verified', 'credential_match_verified', 'authorization_verified', 'issuance_allowed', 'writes_allowed'] as $flag) {
                self::assertFalse($result[$flag]);
            }
            self::assertStringNotContainsString($secret, json_encode($result, JSON_THROW_ON_ERROR));
            // An unused alias cannot establish a valid assignment.
            $alias = $definition->identityField === 'client_key' ? 'client_id' : 'client_key';
            $runtime['binding'][$alias] = 'seo_caller';
            $runtime['binding'][$definition->identityField] = 'another_caller';
            self::assertSame('blocked', $this->inspect($registry, $purpose, $runtime, $persisted)['status']);
        }
    }

    public function test_partial_assignments_remain_pending(): void
    {
        $registry = new SeoCredentialInstallationRegistry();
        $definition = $this->definition(self::FORMS, true);
        $registry->register($definition);
        $runtime = $this->runtime($definition, ['client_key' => 'seo_caller']);
        $result = $this->inspect($registry, self::FORMS, $runtime, [$definition->identityKey => 'seo_caller']);
        self::assertSame('needs_provisioning', $result['status']);
        self::assertTrue($result['recipient_identity_present']);
        self::assertFalse($result['recipient_secret_present']);
        self::assertFalse($result['core_origin_match']);
    }

    public function test_unowned_keys_unpersisted_values_and_invalid_values_are_blocked_without_disclosure(): void
    {
        $registry = new SeoCredentialInstallationRegistry();
        $definition = $this->definition(self::FORMS, true);
        $registry->register($definition);
        $secret = 'bad-secret-do-not-report';
        $runtime = $this->runtime($definition, ['signing_secret' => $secret]);
        foreach ([[], [$definition->secretKey => $secret]] as $persisted) {
            $result = $this->inspect($registry, self::FORMS, $runtime, $persisted);
            self::assertSame('blocked', $result['status']);
            self::assertStringNotContainsString($secret, json_encode($result, JSON_THROW_ON_ERROR));
        }
        $runtime = $this->runtime($definition);
        $runtime['client_environment_keys'] = [];
        self::assertSame('blocked', $this->inspect($registry, self::FORMS, $runtime)['status']);
    }

    public function test_wrong_identity_or_origin_never_authorizes_a_replacement(): void
    {
        $registry = new SeoCredentialInstallationRegistry();
        $definition = $this->definition(self::DONATIONS, true);
        $registry->register($definition);
        $runtime = $this->runtime($definition, ['client_id' => 'different_caller', 'base_url' => 'http://wrong-core.test']);
        $result = $this->inspect($registry, self::DONATIONS, $runtime, [
            $definition->identityKey => 'different_caller', $definition->originKey => 'http://wrong-core.test',
        ]);
        self::assertSame('blocked', $result['status']);
        self::assertFalse($result['writes_allowed']);
    }

    public function test_unregistered_purpose_fails_closed_but_new_registered_owner_needs_no_inspector_change(): void
    {
        $registry = new SeoCredentialInstallationRegistry();
        $definition = new SeoInternalCredentialDefinition('fixture.checkout', 'fixture', 'core', true,
            'fixture.core', 'ENGAGE_SEO_FIXTURE_ID', 'ENGAGE_SEO_FIXTURE_SECRET', 'ENGAGE_SEO_FIXTURE_URL');
        $runtime = $this->runtime($definition);
        $result = $this->inspect($registry, $definition->purpose, $runtime);
        self::assertSame('blocked', $result['status']);
        self::assertContains('owner_registration_missing', $result['findings']);
        $registry->register($definition);
        self::assertSame('needs_provisioning', $this->inspect($registry, $definition->purpose, $runtime)['status']);
    }

    public function test_selected_client_environment_and_origin_are_still_required(): void
    {
        $registry = new SeoCredentialInstallationRegistry();
        $definition = $this->definition(self::FORMS, true);
        $registry->register($definition);
        foreach (['client_key' => 'other', 'environment' => 'production', 'site_origin' => 'http://other.test'] as $key => $value) {
            $runtime = $this->runtime($definition);
            $runtime[$key] = $value;
            self::assertSame('blocked', $this->inspect($registry, self::FORMS, $runtime)['status']);
        }
        $runtime = [...$this->runtime($definition), 'environment' => 'staging'];
        $result = (new SeoCredentialRecipientInspector(new SeoCredentialInstallationContract($registry)))->inspect(
            self::FORMS, 'seo_caller', 'fixture-seo', 'staging', self::SOURCE, self::DESTINATION, $runtime,
        );
        self::assertSame('blocked', $result['status']);
    }

    public function test_invalid_client_and_caller_are_not_echoed(): void
    {
        $registry = new SeoCredentialInstallationRegistry();
        $definition = $this->definition(self::FORMS, true);
        $registry->register($definition);
        $result = (new SeoCredentialRecipientInspector(new SeoCredentialInstallationContract($registry)))->inspect(
            self::FORMS, 'invalid caller', '../invalid-client', 'local', self::SOURCE, self::DESTINATION, $this->runtime($definition),
        );
        self::assertSame('blocked', $result['status']);
        self::assertNull($result['client_key']);
        self::assertNull($result['caller_id']);
    }
}
