<?php

namespace BiztechEG\VodafoneSms\Events;

use BiztechEG\VodafoneSms\Events\Concerns\SerializesWithoutTexts;
use BiztechEG\VodafoneSms\Results\SubmitResult;

/**
 * Vodafone refused a whole request. Fired just before the RequestRejectedException is thrown (or recorded, in a campaign).
 *
 * The result carries the account name, the endpoint and the submission. Queued
 * listeners and recorders get it without the SMS texts (SerializesWithoutTexts).
 */
final class SmsRequestRejected
{
    use SerializesWithoutTexts;

    public function __construct(public readonly SubmitResult $result) {}
}
