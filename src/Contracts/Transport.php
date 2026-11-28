<?php

namespace BiztechEG\VodafoneSms\Contracts;

use BiztechEG\VodafoneSms\Accounts\Account;
use BiztechEG\VodafoneSms\Data\Submission;
use BiztechEG\VodafoneSms\Enums\Endpoint;
use BiztechEG\VodafoneSms\Exceptions\TransportException;
use BiztechEG\VodafoneSms\Results\SubmitResult;

/**
 * Delivers a prepared submission and returns Vodafone's answer as it is. It
 * does not throw for a rejected request (the gateway decides that), only when
 * no usable answer came back.
 */
interface Transport
{
    /**
     * @throws TransportException
     */
    public function submit(Account $account, Endpoint $endpoint, Submission $submission): SubmitResult;
}
