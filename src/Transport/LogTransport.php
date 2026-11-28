<?php

namespace BiztechEG\VodafoneSms\Transport;

use BiztechEG\VodafoneSms\Accounts\Account;
use BiztechEG\VodafoneSms\Contracts\Transport;
use BiztechEG\VodafoneSms\Data\Submission;
use BiztechEG\VodafoneSms\Enums\Endpoint;
use BiztechEG\VodafoneSms\Enums\ResultStatus;
use BiztechEG\VodafoneSms\Enums\SmsStatus;
use BiztechEG\VodafoneSms\Results\SubmitResult;
use Psr\Log\LoggerInterface;

/**
 * The "log" driver: sends nothing and writes every message, number and text
 * included, to a log, then answers as Vodafone would on success. Meant for
 * development machines, which are not on Vodafone's IP whitelist. It needs no
 * credentials.
 */
final class LogTransport implements Transport
{
    public function __construct(private readonly LoggerInterface $logger) {}

    public function submit(Account $account, Endpoint $endpoint, Submission $submission): SubmitResult
    {
        foreach ($submission->messages as $message) {
            $this->logger->info('vodafone-sms.log-driver', [
                'account' => $account->name,
                'endpoint' => $endpoint->value,
                'sender' => $message->sender,
                'to' => $message->to,
                'text' => $message->text,
                'reference' => $submission->reference,
            ]);
        }

        return new SubmitResult(
            account: $account->name,
            endpoint: $endpoint,
            submission: $submission,
            status: ResultStatus::Success,
            statuses: array_fill(0, $submission->count(), SmsStatus::Submitted),
        );
    }
}
