<?php

namespace BiztechEG\VodafoneSms\Enums;

/**
 * Vodafone splits sends into two interfaces with the same request format.
 *
 * Notification: a message meant for one person (OTP, alerts, receipts).
 * Campaign: the same or a similar text to many people.
 *
 * Campaign traffic sent through the notification interface is detected by
 * Vodafone and suspends the account for a while.
 */
enum Endpoint: string
{
    case Notification = 'notification';
    case Campaign = 'campaign';

    public function url(string $baseUrl): string
    {
        $baseUrl = rtrim($baseUrl, '/');

        return $this === self::Notification ? $baseUrl.'/Notification' : $baseUrl.'/';
    }
}
