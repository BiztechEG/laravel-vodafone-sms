<?php

namespace BiztechEG\VodafoneSms\Tests\Fixtures;

use Illuminate\Notifications\Notifiable;

final class SmsUser
{
    use Notifiable;

    public function __construct(public ?string $phone) {}

    public function routeNotificationForVodafoneSms(): ?string
    {
        return $this->phone;
    }

    public function getKey(): int
    {
        return 1;
    }
}
