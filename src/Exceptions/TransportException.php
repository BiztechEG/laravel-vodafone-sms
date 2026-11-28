<?php

namespace BiztechEG\VodafoneSms\Exceptions;

/**
 * No usable answer came back: a network error, a timeout, an HTTP error or a
 * body that is not Vodafone's XML.
 *
 * The messages may or may not have been sent. Do not resend automatically
 * unless a duplicate SMS is acceptable (an OTP usually is, a receipt is not).
 */
class TransportException extends VodafoneSmsException
{
    public function __construct(string $message, public readonly ?int $httpStatus = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
