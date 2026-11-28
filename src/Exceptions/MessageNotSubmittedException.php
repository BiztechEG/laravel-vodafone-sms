<?php

namespace BiztechEG\VodafoneSms\Exceptions;

use BiztechEG\VodafoneSms\Results\MessageResult;
use BiztechEG\VodafoneSms\Results\SubmitResult;

/**
 * Vodafone accepted the request but did not submit the message (its status is
 * FAILED_TO_SUBMITTED, SUSPENDED, INVALID or unknown). Thrown by the
 * notification channel, so a queued notification fails and can be retried
 * instead of counting as sent. send() itself returns the result instead.
 */
class MessageNotSubmittedException extends VodafoneSmsException
{
    public function __construct(public readonly SubmitResult $result)
    {
        $statuses = array_unique(array_map(fn (MessageResult $r) => $r->status->value, $result->failed()));

        parent::__construct(sprintf(
            'Vodafone SMS accepted the request but did not submit the message (%s).%s',
            implode(', ', $statuses),
            $this->retryable() ? ' It can be retried later.' : '',
        ));
    }

    /**
     * Every message that was not submitted failed for a reason that may pass
     * on a later try (FAILED_TO_SUBMITTED: a rate limit).
     */
    public function retryable(): bool
    {
        foreach ($this->result->failed() as $failed) {
            if (! $failed->status->isRetryable()) {
                return false;
            }
        }

        return $this->result->failed() !== [];
    }
}
