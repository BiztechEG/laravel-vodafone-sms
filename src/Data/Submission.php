<?php

namespace BiztechEG\VodafoneSms\Data;

/**
 * One request to Vodafone: 1 to 1000 messages, ready to send. Every message
 * already has a normalized number and a real sender name.
 */
final class Submission
{
    /**
     * @param  list<SmsMessage>  $messages
     */
    public function __construct(
        public readonly array $messages,
        /** Sent as ExternalTrxId; shows in Vodafone's portal reports. */
        public readonly ?string $reference = null,
    ) {}

    public function count(): int
    {
        return count($this->messages);
    }

    /**
     * @return list<string>
     */
    public function recipients(): array
    {
        return array_map(fn (SmsMessage $message) => $message->to, $this->messages);
    }
}
