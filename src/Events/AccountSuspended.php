<?php

namespace BiztechEG\VodafoneSms\Events;

use BiztechEG\VodafoneSms\Results\SubmitResult;

/**
 * Vodafone answered SUSPENDED for at least one message: the account is suspended for sending campaign traffic through the notification interface. Alert someone; sends will keep failing for a while.
 *
 * The result carries the account name, the endpoint and the submission. Queued
 * listeners get it without the SMS texts, and recorders that json_encode it
 * get metadata only (see SubmitResult).
 */
final class AccountSuspended
{
    public function __construct(public readonly SubmitResult $result) {}
}
