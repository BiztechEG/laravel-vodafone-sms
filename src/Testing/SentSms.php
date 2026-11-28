<?php

namespace BiztechEG\VodafoneSms\Testing;

use BiztechEG\VodafoneSms\Data\SmsMessage;
use BiztechEG\VodafoneSms\Enums\Endpoint;
use BiztechEG\VodafoneSms\Enums\SmsStatus;

/**
 * One message of a request the fake took in, as it would have gone to Vodafone
 * (number normalized, sender resolved to the real sender name). $accepted is
 * false when the whole request was refused or failed (rejectNext(),
 * throwNext()); its status is then Unknown.
 */
final class SentSms
{
    public readonly string $to;

    public readonly string $text;

    public readonly string $sender;

    public function __construct(
        public readonly string $account,
        public readonly Endpoint $endpoint,
        SmsMessage $message,
        public readonly ?string $reference,
        public readonly SmsStatus $status,
        public readonly bool $accepted = true,
    ) {
        $this->to = $message->to;
        $this->text = $message->text;
        $this->sender = (string) $message->sender;
    }
}
