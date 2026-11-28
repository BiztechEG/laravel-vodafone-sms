<?php

namespace BiztechEG\VodafoneSms\Exceptions;

use BiztechEG\VodafoneSms\Results\SubmitResult;

/**
 * Vodafone answered with a ResultStatus this version does not know, with no
 * per-message SMSStatus and no error code. Nothing in the answer says
 * whether the messages went out, so it is treated like a timeout: they may
 * have been sent. A campaign stops here and leaves the chunk out of unsent().
 */
class UnknownOutcomeException extends TransportException
{
    public function __construct(public readonly SubmitResult $result)
    {
        parent::__construct(sprintf(
            'Vodafone SMS answered a status this package does not know (%s) and nothing else: the messages may have been sent.',
            $result->quotableRawStatus() ?? 'not shown: it does not look like a status',
        ));
    }
}
