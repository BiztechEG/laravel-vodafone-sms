<?php

namespace BiztechEG\VodafoneSms\Results;

use BiztechEG\VodafoneSms\Data\SmsMessage;
use BiztechEG\VodafoneSms\Enums\SmsStatus;

final class MessageResult
{
    public function __construct(
        public readonly SmsMessage $message,
        public readonly SmsStatus $status,
    ) {}

    public function submitted(): bool
    {
        return $this->status->isSubmitted();
    }
}
