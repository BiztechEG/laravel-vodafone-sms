<?php

/*
|--------------------------------------------------------------------------
| Vodafone E'len SMS (web2sms)
|--------------------------------------------------------------------------
|
| Secrets have no defaults on purpose. Put them in your .env only. They are
| checked when a message is actually sent, never at boot, so installing the
| package cannot break an app whose .env is not filled in yet.
|
*/

return [

    /*
     | "vodafone" sends for real. "log" sends nothing and writes each message
     | (number and text included) to log_channel instead: use it on machines
     | whose IP is not on Vodafone's whitelist (every developer laptop). Never
     | use "log" in production: the doctor command fails it there.
     */
    'driver' => env('VODAFONE_SMS_DRIVER', 'vodafone'),

    /*
     | The account used when you don't name one.
     */
    'default' => env('VODAFONE_SMS_ACCOUNT', 'main'),

    /*
     | One entry per E'len account. Every key below "accounts.*" except the
     | credentials can also be set once at the top level (see "defaults").
     |
     | senders: the sender names Vodafone assigned to the account. Either a
     | list, or a map of your own aliases to sender names, so app code asks
     | for a purpose and not a brand string:
     |
     |     'senders' => ['otp' => 'TenderEG', 'promo' => 'TenderOffers'],
     |
     | A sender that is not listed here is refused before anything is sent.
     | An empty list allows any sender, so the list is worth filling in.
     |
     | default_sender: an alias or a sender name. It can be left out when the
     | account has exactly one sender.
     */
    'accounts' => [
        'main' => [
            'account_id' => env('VODAFONE_SMS_ACCOUNT_ID'),
            'password' => env('VODAFONE_SMS_PASSWORD'),
            'secret' => env('VODAFONE_SMS_SECRET'),
            'senders' => array_values(array_filter(array_map('trim', explode(',', (string) env('VODAFONE_SMS_SENDERS', ''))))),
            'default_sender' => env('VODAFONE_SMS_SENDER'),
        ],
    ],

    /*
     | Settings shared by every account. An account may override any of them.
     */
    'defaults' => [

        /*
         | How the Secure Hash Secret Key becomes the HMAC key.
         |
         |   raw  the key string as it is. This is what reproduces both worked
         |        examples in Vodafone's own interface document (V5.0).
         |   hex  the hex-decoded bytes, which is what the same document's text
         |        tells you to do.
         |
         | If Vodafone answers 9021 ("incorrect Secure Hash") with a key you
         | know is right, switch this.
         */
        'key_mode' => env('VODAFONE_SMS_KEY_MODE', 'raw'),

        /*
         | The submit endpoint. "/Notification" is appended for notification
         | sends (OTP and other one-person messages).
         */
        'base_url' => env('VODAFONE_SMS_BASE_URL', 'https://e3len.vodafone.com.eg/web2sms/sms/submit'),

        /*
         | Accept international numbers (00… / +…). Off by default: most
         | accounts are local-only and Vodafone answers 9003 for them.
         */
        'allow_international' => false,

        /*
         | A message longer than this many SMS segments is refused before it is
         | sent (each segment is billed). Arabic text gets 70 characters in one
         | SMS and 67 per segment after that. null = no limit.
         */
        'max_segments' => 6,

        'http' => [
            'timeout' => (int) env('VODAFONE_SMS_TIMEOUT', 15),
            'connect_timeout' => (int) env('VODAFONE_SMS_CONNECT_TIMEOUT', 5),
        ],
    ],

    'notification' => [
        /*
         | Most messages one notification request may carry. Vodafone suspends
         | an account that sends campaign traffic through the notification
         | interface, so bulk sends must use campaign() instead.
         */
        'max_messages' => 10,
    ],

    'campaign' => [
        /*
         | Messages per request. Vodafone accepts at most 1000.
         */
        'chunk_size' => 1000,

        /*
         | Drop a message that repeats an earlier one in the same campaign (same
         | number, sender and text). Personalised texts to one number are kept.
         */
        'dedupe' => true,
    ],

    /*
     | Give every request an ExternalTrxId (a ULID) when the caller does not
     | pass a reference. It shows in Vodafone's portal reports, so a message
     | can be traced from your logs to theirs.
     */
    'auto_reference' => false,

    /*
     | Log channel. With the "vodafone" driver only metadata is logged (account,
     | endpoint, counts, result, error code): never numbers, texts or secrets.
     | null = no logging (the "log" driver then falls back to your default
     | channel).
     */
    'log_channel' => env('VODAFONE_SMS_LOG_CHANNEL'),

];
