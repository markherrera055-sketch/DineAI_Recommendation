<?php

namespace App\Services\Recommendations\Collaborative;

use RuntimeException;
use Throwable;

/**
 * The KNN model can't be used (missing, damaged, tampered with, synthetic outside tests,
 * incompatible), or a dataset can't be exported. The message is technical, for logs and the
 * artisan commands; customers never see it, because recommendations fall back to the
 * content-based engine.
 */
class KnnUnavailableException extends RuntimeException
{
    public const NOT_INSTALLED = 'not_installed';

    public const POINTER_INVALID = 'pointer_invalid';

    public const RELEASE_MISSING = 'release_missing';

    public const MANIFEST_INVALID = 'manifest_invalid';

    public const INCOMPATIBLE = 'incompatible';

    public const CHECKSUM_MISMATCH = 'checksum_mismatch';

    public const PINNED_MISMATCH = 'pinned_mismatch';

    public const FILE_MISSING = 'file_missing';

    public const FILE_UNREADABLE = 'file_unreadable';

    public const INVALID_DATA = 'invalid_data';

    public const SELFTEST_FAILED = 'selftest_failed';

    public const SYNTHETIC_REFUSED = 'synthetic_refused';

    public const GATE_FAILED = 'gate_failed';

    public const INSECURE_LOCATION = 'insecure_location';

    public const LOCKED = 'locked';

    public const KEY_MISSING = 'pseudonym_key_missing';

    /** An evaluation-only bundle (trained before the test window) offered for installation, or the reverse. */
    public const WRONG_PURPOSE = 'wrong_purpose';

    /** The release has no recorded manual quality review, so it may not be activated or served. */
    public const REVIEW_REQUIRED = 'review_required';

    /** The review cannot be recorded: missing reviewer, or an evaluation report that does not support it. */
    public const REVIEW_INVALID = 'review_invalid';

    public function __construct(public readonly string $reason, string $detail, ?Throwable $previous = null)
    {
        parent::__construct($detail, 0, $previous);
    }
}
