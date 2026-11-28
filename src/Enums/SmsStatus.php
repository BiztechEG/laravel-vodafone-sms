<?php

namespace BiztechEG\VodafoneSms\Enums;

/**
 * The status of one message inside an accepted request. Vodafone returns one
 * per message, in the order the messages were sent.
 *
 * SUBMITTED only means queued for the SMSC: the API has no delivery report.
 */
enum SmsStatus: string
{
    /** Queued for delivery. */
    case Submitted = 'SUBMITTED';
    /** Refused because the account's sending rate was exceeded. Safe to retry later. */
    case FailedToSubmit = 'FAILED_TO_SUBMITTED';
    /** The account is suspended for sending campaign traffic through the notification interface. */
    case Suspended = 'SUSPENDED';
    /** The message has an invalid parameter. Retrying the same message will fail again. */
    case Invalid = 'INVALID';
    /** A value this version of the package does not know, or no status came back for the message. */
    case Unknown = 'UNKNOWN';

    public static function parse(?string $value): self
    {
        return self::tryFrom(strtoupper(trim((string) $value))) ?? self::Unknown;
    }

    public function isSubmitted(): bool
    {
        return $this === self::Submitted;
    }

    public function isRetryable(): bool
    {
        return $this === self::FailedToSubmit;
    }
}
