<?php

namespace Tests\Feature\HumanVerification;

use App\Features\Forms\Services\TurnstileFormVerifier;
use App\Integrations\EngageCore\Data\FormSubmissionVerification;
use App\Support\HumanVerification\TurnstileVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class SharedTurnstileVerifierTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('features.enabled', []);
        config()->set('features.disabled', ['forms']);
        config()->set('site_forms.turnstile.site_key', 'fixture-public-key');
        config()->set('site_forms.turnstile.secret_key', 'fixture-private-key');
    }

    public function test_legacy_verifier_and_shared_service_emit_identical_successful_evidence(): void
    {
        Http::fake(['*' => Http::response($this->response())]);
        $evidence = app(TurnstileVerifier::class)->verify($this->request(), 'donations');
        $legacy = app(TurnstileFormVerifier::class)->verify($this->request(), 'donations');
        self::assertNotNull($evidence);
        self::assertInstanceOf(FormSubmissionVerification::class, $legacy);
        self::assertSame($evidence->toArray(), $legacy->toArray());
        self::assertSame('passed', $evidence->toArray()['outcome']);
        self::assertStringNotContainsString('fixture-token', json_encode($evidence->toArray(), JSON_THROW_ON_ERROR));
    }

    public static function rejectedEvidence(): array
    {
        return [
            'rejected challenge' => [['success' => false], 0, 200],
            'wrong action' => [['action' => 'forms'], 0, 200],
            'wrong hostname' => [['hostname' => 'other.example.test'], 0, 200],
            'missing timestamp' => [['challenge_ts' => null], 0, 200],
            'stale' => [[], -600, 200],
            'future' => [[], 120, 200],
            'provider failure' => [[], 0, 503],
        ];
    }

    #[DataProvider('rejectedEvidence')]
    public function test_untrusted_challenge_evidence_is_denied(array $overrides, int $offset, int $status): void
    {
        $response = array_replace($this->response($offset), $overrides);
        Http::fake(['*' => Http::response($response, $status)]);
        self::assertNull(app(TurnstileVerifier::class)->verify($this->request(), 'donations'));
    }

    public function test_missing_configuration_does_not_contact_provider(): void
    {
        config()->set('site_forms.turnstile.secret_key', '');
        Http::fake();
        self::assertNull(app(TurnstileVerifier::class)->verify($this->request(), 'donations'));
        Http::assertNothingSent();
    }

    public function test_test_key_metadata_bypass_is_restricted_to_local_and_testing(): void
    {
        config()->set('site_forms.turnstile.site_key', '1x00000000000000000000AA');
        config()->set('site_forms.turnstile.secret_key', '1x0000000000000000000000000000000AA');
        Http::fake(['*' => Http::response(['success' => true])]);
        self::assertNotNull(app(TurnstileVerifier::class)->verify($this->request(), 'donations'));
        $this->app->instance('env', 'production');
        try {
            self::assertNull(app(TurnstileVerifier::class)->verify($this->request(), 'donations'));
        } finally {
            $this->app->instance('env', 'testing');
        }
    }

    private function request(): Request
    {
        return Request::create('https://seo.example.test/donate', 'POST', ['cf-turnstile-response' => 'fixture-token']);
    }

    private function response(int $offset = 0): array
    {
        return [
            'success' => true,
            'hostname' => 'seo.example.test',
            'action' => 'donations',
            'challenge_ts' => now()->addSeconds($offset)->toIso8601String(),
        ];
    }
}
