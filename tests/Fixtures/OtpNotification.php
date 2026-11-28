<?php

namespace BiztechEG\VodafoneSms\Tests\Fixtures;

use BiztechEG\VodafoneSms\Notifications\VodafoneSmsMessage;
use Illuminate\Notifications\Notification;

final class OtpNotification extends Notification
{
    public function __construct(
        private readonly string $code,
        private readonly ?string $account = null,
        private readonly ?string $sender = null,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['vodafone-sms'];
    }

    public function toVodafoneSms(object $notifiable): VodafoneSmsMessage
    {
        return VodafoneSmsMessage::create("Your code is {$this->code}")
            ->account($this->account)
            ->sender($this->sender)
            ->reference("otp-{$this->code}");
    }
}
