<?php

namespace BiztechEG\VodafoneSms\Events;

use BiztechEG\VodafoneSms\Events\Concerns\SerializesWithoutTexts;
use BiztechEG\VodafoneSms\Results\SubmitResult;

/**
 * Vodafone accepted a request. Check $result->messages for each message's status (SUBMITTED, FAILED_TO_SUBMITTED, ...).
 *
 * The result carries the account name, the endpoint and the submission. Queued
 * listeners and recorders get it without the SMS texts (SerializesWithoutTexts).
 */
final class SmsSubmitted
{
    use SerializesWithoutTexts;

    public function __construct(public readonly SubmitResult $result) {}
}
