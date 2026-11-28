<?php

namespace BiztechEG\VodafoneSms\Events;

use BiztechEG\VodafoneSms\Results\SubmitResult;

/**
 * Vodafone accepted a request. Check $result->messages for each message's status (SUBMITTED, FAILED_TO_SUBMITTED, ...).
 *
 * The result carries the account name, the endpoint and the submission. Queued
 * listeners get it without the SMS texts, and recorders that json_encode it
 * get metadata only (see SubmitResult).
 */
final class SmsSubmitted
{
    public function __construct(public readonly SubmitResult $result) {}
}
