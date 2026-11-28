<?php

namespace BiztechEG\VodafoneSms\Data;

/**
 * One SMS. Build it with make(); the gateway normalizes the number and
 * resolves the sender (an alias, a sender name, or the account's default)
 * before anything is sent.
 */
final class SmsMessage
{
    public function __construct(
        public readonly string $to,
        public readonly string $text,
        /** An alias or a sender name; null = the account's default sender. */
        public readonly ?string $sender = null,
    ) {}

    public static function make(string $to, string $text, ?string $sender = null): self
    {
        return new self($to, $text, $sender);
    }

    public function withTo(string $to): self
    {
        return new self($to, $this->text, $this->sender);
    }

    public function withSender(?string $sender): self
    {
        return new self($this->to, $this->text, $sender);
    }
}
