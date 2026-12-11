<?php

namespace App\Integrations\EngageCore\Data;

use App\Support\HumanVerification\HumanVerificationEvidence;

/** Existing integration DTO remains source-compatible with shared evidence. */
final readonly class FormSubmissionVerification extends HumanVerificationEvidence {}
