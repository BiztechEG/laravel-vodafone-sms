<?php

namespace BiztechEG\VodafoneSms\Facades;

use BiztechEG\VodafoneSms\Gateway;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \BiztechEG\VodafoneSms\Gateway account(?string $name = null)
 * @method static \BiztechEG\VodafoneSms\Gateway using(array<string, mixed> $config, string $name = 'runtime')
 * @method static \BiztechEG\VodafoneSms\Gateway sender(string $sender)
 * @method static \BiztechEG\VodafoneSms\Results\SubmitResult send(string|list<string> $to, string $text, ?string $reference = null)
 * @method static \BiztechEG\VodafoneSms\Results\SubmitResult sendMany(iterable<\BiztechEG\VodafoneSms\Data\SmsMessage> $messages, ?string $reference = null)
 * @method static \BiztechEG\VodafoneSms\Results\CampaignResult campaign(iterable<string|int|\Stringable|\BiztechEG\VodafoneSms\Data\SmsMessage> $recipients, ?string $text = null, ?string $reference = null)
 * @method static \BiztechEG\VodafoneSms\Results\SubmitResult submit(\BiztechEG\VodafoneSms\Enums\Endpoint $endpoint, iterable<\BiztechEG\VodafoneSms\Data\SmsMessage> $messages, ?string $reference = null)
 * @method static \BiztechEG\VodafoneSms\Data\Submission prepare(iterable<\BiztechEG\VodafoneSms\Data\SmsMessage> $messages, ?string $reference = null)
 * @method static \BiztechEG\VodafoneSms\Support\TextInfo analyze(string $text)
 * @method static string normalize(string $number, bool $allowInternational = false)
 * @method static void resolveAccountsUsing(?\Closure $resolver)
 * @method static \BiztechEG\VodafoneSms\Accounts\AccountRepository accounts()
 * @method static \BiztechEG\VodafoneSms\Testing\VodafoneSmsFake fake(bool $checkCredentials = false)
 * @method static void useTransport(?\BiztechEG\VodafoneSms\Contracts\Transport $transport)
 *
 * @see \BiztechEG\VodafoneSms\VodafoneSms
 * @see Gateway
 */
class VodafoneSms extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \BiztechEG\VodafoneSms\VodafoneSms::class;
    }
}
