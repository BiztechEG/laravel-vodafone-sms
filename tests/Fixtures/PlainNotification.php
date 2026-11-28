<?php

namespace BiztechEG\VodafoneSms\Tests\Fixtures;

use Illuminate\Notifications\Notification;

final class PlainNotification extends Notification
{
    public function __construct(private readonly string $text, private readonly string $channel = 'vodafone-sms') {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return [$this->channel];
    }

    public function toVodafoneSms(object $notifiable): string
    {
        return $this->text;
    }
}
