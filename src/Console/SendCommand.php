<?php

namespace BiztechEG\VodafoneSms\Console;

use BiztechEG\VodafoneSms\Data\SmsMessage;
use BiztechEG\VodafoneSms\Enums\Endpoint;
use BiztechEG\VodafoneSms\Exceptions\VodafoneSmsException;
use BiztechEG\VodafoneSms\Http\SecureHash;
use BiztechEG\VodafoneSms\Support\TextInfo;
use BiztechEG\VodafoneSms\VodafoneSms;
use Illuminate\Console\Command;

/**
 * Sends one test SMS, or shows what would be sent (--dry-run). Meant for the
 * first live test on a whitelisted server.
 */
final class SendCommand extends Command
{
    protected $signature = 'vodafone-sms:send
        {to : The receiver number (any accepted format)}
        {text : The message text}
        {--account= : Account name (default account if omitted)}
        {--sender= : Sender alias or name (account default if omitted)}
        {--reference= : ExternalTrxId to send}
        {--campaign : Use the campaign interface instead of the notification one}
        {--dry-run : Validate and show the request; send nothing}';

    protected $description = 'Send a test SMS through Vodafone E\'len (or preview it with --dry-run)';

    public function handle(VodafoneSms $sms): int
    {
        $endpoint = $this->option('campaign') ? Endpoint::Campaign : Endpoint::Notification;

        try {
            $gateway = $sms->account($this->stringOption('account'));

            if ($this->stringOption('sender') !== null) {
                $gateway = $gateway->sender((string) $this->stringOption('sender'));
            }

            $input = SmsMessage::make((string) $this->argument('to'), (string) $this->argument('text'));
            $submission = $gateway->prepare([$input], $this->stringOption('reference'));
        } catch (VodafoneSmsException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $account = $gateway->account();
        $message = $submission->messages[0];
        $info = TextInfo::analyze($message->text);

        $this->table(['', ''], [
            ['Account', $account->name],
            ['Interface', $endpoint->value.' → '.$endpoint->url($account->baseUrl)],
            ['Sender', $message->sender],
            ['To', $message->to],
            ['Encoding', $info->isUnicode() ? 'UTF-16 (Unicode)' : 'GSM 7-bit'],
            ['Length / segments', "{$info->length} / {$info->segments}"],
            ['Reference', $submission->reference ?? '(none)'],
            ['Key mode', $account->keyMode],
        ]);

        if ($this->option('dry-run')) {
            try {
                $accountId = $account->accountId();
            } catch (VodafoneSmsException) {
                $accountId = '(account_id not set)';
            }

            $this->line('String to sign (password masked):');
            $this->line('  '.SecureHash::stringToSign($accountId, '********', $submission));
            $this->info('Dry run: nothing was sent.');

            return self::SUCCESS;
        }

        try {
            // The input, not the prepared copy: preparing a prepared message
            // would resolve its sender a second time.
            $result = $gateway->submit($endpoint, [$input], $submission->reference);
        } catch (VodafoneSmsException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $status = $result->first()?->status;
        $this->line("ResultStatus: {$result->status->value}");
        $this->line('SMSStatus: '.($status->value ?? '(none)'));

        if ($result->successful()) {
            $this->info('Accepted by Vodafone (queued for delivery; the API has no delivery report).');

            return self::SUCCESS;
        }

        $this->warn('Vodafone accepted the request but did not submit the message.');

        return self::FAILURE;
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
