<?php

namespace BiztechEG\VodafoneSms\Notifications;

use BiztechEG\VodafoneSms\Exceptions\MessageNotSubmittedException;
use BiztechEG\VodafoneSms\Results\SubmitResult;
use BiztechEG\VodafoneSms\VodafoneSms;
use Illuminate\Notifications\Notification;
use LogicException;

/**
 * Laravel notification channel. Use "vodafone-sms" (or this class) in via():
 *
 *     public function via(object $notifiable): array { return ['vodafone-sms']; }
 *
 * The number comes from the message's to(), else from the notifiable's
 * routeNotificationForVodafoneSms(), else from
 * Notification::route('vodafone-sms', '010…'). No number = nothing is sent.
 *
 * Each notification is one notification-interface send. Do not notify
 * thousands of users with it: that is campaign traffic, so use
 * VodafoneSms::campaign() instead.
 *
 * Unlike send(), the channel throws when the message was not submitted
 * (MessageNotSubmittedException), so a queued notification fails and is
 * retried rather than counted as sent.
 */
final class VodafoneSmsChannel
{
    public const NAME = 'vodafone-sms';

    public function __construct(private readonly VodafoneSms $sms) {}

    public function send(object $notifiable, Notification $notification): ?SubmitResult
    {
        if (! method_exists($notification, 'toVodafoneSms')) {
            throw new LogicException(get_class($notification).' must define toVodafoneSms() to use the vodafone-sms channel.');
        }

        $message = $notification->toVodafoneSms($notifiable);

        if (is_string($message)) {
            $message = VodafoneSmsMessage::create($message);
        }

        if (! $message instanceof VodafoneSmsMessage) {
            throw new LogicException(get_class($notification).'::toVodafoneSms() must return a string or a VodafoneSmsMessage.');
        }

        $to = $message->to ?? $this->route($notifiable, $notification);

        if ($to === null || trim($to) === '') {
            return null;
        }

        $gateway = $this->sms->account($message->account);

        if ($message->sender !== null) {
            $gateway = $gateway->sender($message->sender);
        }

        $result = $gateway->send($to, $message->content, $message->reference);

        if (! $result->successful()) {
            throw new MessageNotSubmittedException($result);
        }

        return $result;
    }

    private function route(object $notifiable, Notification $notification): ?string
    {
        if (! method_exists($notifiable, 'routeNotificationFor')) {
            return null;
        }

        $route = $notifiable->routeNotificationFor(self::NAME, $notification)
            ?? $notifiable->routeNotificationFor(self::class, $notification);

        return is_scalar($route) ? (string) $route : null;
    }
}
