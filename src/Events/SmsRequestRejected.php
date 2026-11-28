<?php

namespace BiztechEG\VodafoneSms\Events;

use BiztechEG\VodafoneSms\Results\SubmitResult;

/**
 * Vodafone refused a whole request. Fired just before the RequestRejectedException is thrown (or recorded, in a campaign).
 *
 * The result carries the account name, the endpoint and the submission. Queued
 * listeners get it without the SMS texts, and recorders that json_encode it
 * get metadata only (see SubmitResult).
 */
final class SmsRequestRejected
{
    public function __construct(public readonly SubmitResult $result) {}
}
