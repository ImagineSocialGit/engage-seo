<?php

namespace App\Support\Deployment\Credentials;

/** Compatibility view of the package-owned installation evidence; never approval. */
final class SeoCredentialRecipientInspector
{
    public function __construct(private readonly SeoCredentialInstallationContract $installation) {}

    /**
     * @param array<string, mixed> $runtime Selected runtime identity and the requested owner's binding
     * @param array<string, string> $persisted Private selected-client environment snapshot
     * @return array<string, mixed> Redacted pairing evidence, never authorization
     */
    public function inspect(
        string $purpose,
        string $callerId,
        string $expectedClient,
        string $expectedEnvironment,
        string $expectedSourceOrigin,
        string $expectedCoreOrigin,
        array $runtime,
        array $persisted = [],
    ): array {
        $report = $this->installation->inspect(
            $purpose, $callerId, $expectedClient, $expectedEnvironment,
            $expectedSourceOrigin, $expectedCoreOrigin, $runtime, $persisted,
        );
        $status = match ($report['status']) {
            'pending_delivery' => 'needs_provisioning',
            'existing_secret_unverified' => 'configured_unverified',
            'not_required' => 'not_required',
            default => 'blocked',
        };
        $present = array_column($report['assignments'], 'state', 'role');

        return [
            'schema' => 1,
            'platform' => 'seo',
            'client_key' => preg_match('/\A[a-z][a-z0-9_-]{0,127}\z/D', $expectedClient) === 1 ? $expectedClient : null,
            'environment' => in_array($expectedEnvironment, ['local', 'staging', 'production'], true) ? $expectedEnvironment : null,
            'purpose' => $report['purpose'],
            'destination_platform' => $report['destination_platform'],
            'caller_id' => preg_match('/\A[a-z][a-z0-9_.-]{0,127}\z/D', $callerId) === 1 ? $callerId : null,
            'status' => $status,
            'capability_selected' => $report['capability_selected'],
            'recipient_identity_present' => ($present['caller_identity'] ?? null) === 'present_unverified',
            'recipient_secret_present' => ($present['signing_secret'] ?? null) === 'present_unverified',
            'source_origin_match' => $status !== 'blocked',
            'core_origin_match' => $report['capability_selected']
                ? ($present['destination_origin'] ?? null) === 'present_unverified' : null,
            'findings' => $report['findings'],
            'peer_verified' => false,
            'credential_match_verified' => false,
            'authorization_verified' => false,
            'issuance_allowed' => false,
            'writes_allowed' => false,
        ];
    }
}
