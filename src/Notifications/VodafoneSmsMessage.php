<?php

namespace BiztechEG\VodafoneSms\Notifications;

/**
 * What a notification's toVodafoneSms() returns (a plain string works too):
 *
 *     public function toVodafoneSms(object $notifiable): VodafoneSmsMessage
 *     {
 *         return VodafoneSmsMessage::create("Your code is {$this->code}")->sender('otp');
 *     }
 */
final class VodafoneSmsMessage
{
    public ?string $account = null;

    public ?string $sender = null;

    public ?string $reference = null;

    /** Overrides the notifiable's route for this message. */
    public ?string $to = null;

    public function __construct(public string $content = '') {}

    public static function create(string $content = ''): self
    {
        return new self($content);
    }

    public function content(string $content): self
    {
        $this->content = $content;

        return $this;
    }

    public function account(?string $account): self
    {
        $this->account = $account;

        return $this;
    }

    public function sender(?string $sender): self
    {
        $this->sender = $sender;

        return $this;
    }

    public function reference(?string $reference): self
    {
        $this->reference = $reference;

        return $this;
    }

    public function to(?string $to): self
    {
        $this->to = $to;

        return $this;
    }
}
