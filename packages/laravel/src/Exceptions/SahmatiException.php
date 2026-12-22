<?php

namespace Sahmati\Laravel\Exceptions;

use RuntimeException;

/**
 * Error with a spec error code (spec/conformance/README.md).
 */
class SahmatiException extends RuntimeException
{
    public const NO_PUBLISHED_NOTICE = 'NO_PUBLISHED_NOTICE';

    public const NOTICE_INCOMPLETE = 'NOTICE_INCOMPLETE';

    public const NOT_CONSENT_BASED = 'NOT_CONSENT_BASED';

    public const CHILD_NEEDS_GUARDIAN = 'CHILD_NEEDS_GUARDIAN';

    public const CHILD_BLOCKED_PURPOSE = 'CHILD_BLOCKED_PURPOSE';

    public const REJECT_NEEDS_REASON = 'REJECT_NEEDS_REASON';

    public const INVALID_CONFIG = 'INVALID_CONFIG';

    public const UNKNOWN_PURPOSE = 'UNKNOWN_PURPOSE';

    public const NOTIFICATION_INCOMPLETE = 'NOTIFICATION_INCOMPLETE';

    public const REQUEST_CLOSED = 'REQUEST_CLOSED';

    public const NO_ERASURE_SOURCE = 'NO_ERASURE_SOURCE';

    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public static function make(string $code, string $message): self
    {
        return new self($code, $message);
    }
}
