<?php

namespace App\Features\Forms\Services;

use App\Integrations\EngageCore\Data\FormSubmissionVerification;
use App\Support\HumanVerification\TurnstileVerifier;
use Illuminate\Http\Request;

/** Compatibility for already-installed packages; new consumers use shared support. */
final class TurnstileFormVerifier
{
    public function verify(Request $request, string $action): ?FormSubmissionVerification
    {
        $evidence = app(TurnstileVerifier::class)->verify($request, $action);

        return $evidence === null ? null : new FormSubmissionVerification(
            provider: $evidence->provider,
            verifiedAt: $evidence->verifiedAt,
            hostname: $evidence->hostname,
            action: $evidence->action,
        );
    }
}
