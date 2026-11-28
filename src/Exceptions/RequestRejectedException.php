<?php

namespace BiztechEG\VodafoneSms\Exceptions;

use BiztechEG\VodafoneSms\Enums\ErrorCategory;
use BiztechEG\VodafoneSms\Enums\ErrorCode;
use BiztechEG\VodafoneSms\Enums\ResultStatus;
use BiztechEG\VodafoneSms\Results\SubmitResult;

/**
 * Vodafone answered, and refused the whole request (ResultStatus other than
 * SUCCESS). Nothing in the request was sent.
 */
class RequestRejectedException extends VodafoneSmsException
{
    public function __construct(public readonly SubmitResult $result)
    {
        parent::__construct(self::describe($result), $result->rawCode ?? 0);
    }

    public static function for(SubmitResult $result): self
    {
        return $result->errorCode?->category() === ErrorCategory::Authentication
            ? new AuthenticationException($result)
            : new self($result);
    }

    public function errorCode(): ?ErrorCode
    {
        return $this->result->errorCode;
    }

    public function category(): ?ErrorCategory
    {
        return $this->result->errorCode?->category();
    }

    private static function describe(SubmitResult $result): string
    {
        $message = sprintf('Vodafone SMS rejected the request (%s', $result->status->value);

        if ($result->status === ResultStatus::Unknown && $result->rawStatus !== null && $result->rawStatus !== '') {
            $message .= ': '.preg_replace('/[^A-Za-z0-9_ .-]/', '?', $result->rawStatus);
        }

        if ($result->rawCode !== null) {
            $message .= ' '.$result->rawCode;
        }

        $message .= ')';

        if ($result->errorCode !== null) {
            $message .= ': '.$result->errorCode->description();

            if ($result->errorCode->hint() !== null) {
                $message .= ' '.$result->errorCode->hint();
            }
        }

        return $message;
    }
}
