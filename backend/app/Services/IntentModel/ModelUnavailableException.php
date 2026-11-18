<?php

namespace App\Services\IntentModel;

use RuntimeException;

/**
 * The trained intent model can't be used: it is missing, damaged, tampered with or
 * incompatible. The message is technical (for logs and the artisan commands only); the
 * chatbot shows customers a generic "temporarily unavailable" message instead.
 */
class ModelUnavailableException extends RuntimeException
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

    public const INSECURE_LOCATION = 'insecure_location';

    public const LOCKED = 'locked';

    public function __construct(public readonly string $reason, string $detail, ?\Throwable $previous = null)
    {
        parent::__construct($detail, 0, $previous);
    }
}
