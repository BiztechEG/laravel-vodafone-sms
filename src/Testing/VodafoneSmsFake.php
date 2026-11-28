<?php

namespace BiztechEG\VodafoneSms\Testing;

use BiztechEG\VodafoneSms\Accounts\Account;
use BiztechEG\VodafoneSms\Contracts\Transport;
use BiztechEG\VodafoneSms\Data\Submission;
use BiztechEG\VodafoneSms\Enums\Endpoint;
use BiztechEG\VodafoneSms\Enums\ErrorCode;
use BiztechEG\VodafoneSms\Enums\ResultStatus;
use BiztechEG\VodafoneSms\Enums\SmsStatus;
use BiztechEG\VodafoneSms\Results\SubmitResult;
use BiztechEG\VodafoneSms\Support\Msisdn;
use Closure;
use PHPUnit\Framework\Assert as PHPUnit;
use Throwable;

/**
 * Returned by VodafoneSms::fake(). Records every submission and answers
 * SUCCESS / SUBMITTED, unless told otherwise:
 *
 *     $sms = VodafoneSms::fake();
 *     $sms->rejectNext(ErrorCode::WrongPassword);
 *     $sms->nextStatuses(SmsStatus::FailedToSubmit);
 *     $sms->throwNext(new TransportException('timeout'));
 *
 *     $sms->assertSentTo('01012345678', fn (SentSms $sms) => str_contains($sms->text, '4821'));
 *
 * Numbers in assertions may be written in any accepted format.
 *
 * "Sent" means what Vodafone would have queued: a message whose status is
 * SUBMITTED. attempted() has every message of every request that would have
 * gone to Vodafone: those accepted with another status (FAILED_TO_SUBMITTED,
 * SUSPENDED, INVALID) and those in a request refused or failed as a whole
 * ($accepted false). None of them is in sent() or the assertions. A request
 * that fails the credentials check is not an attempt: in production it never
 * leaves the server.
 *
 * The fake does not read credentials, so tests need no secrets. Pass
 * checkCredentials: true to fake() to make a missing account_id, password
 * or secret (or a secret that is not hex under key_mode hex) fail as it
 * would in production.
 */
final class VodafoneSmsFake implements Transport
{
    /** @var list<SentSms> */
    private array $attempted = [];

    /** @var list<Submission> */
    private array $submissions = [];

    /** @var list<Closure(Account, Endpoint, Submission): SubmitResult> */
    private array $queue = [];

    public function __construct(private readonly bool $checkCredentials = false) {}

    public function submit(Account $account, Endpoint $endpoint, Submission $submission): SubmitResult
    {
        if ($this->checkCredentials) {
            $account->accountId();
            $account->password();
            $account->hmacKey();
        }

        $responder = array_shift($this->queue);

        try {
            $result = $responder !== null
                ? $responder($account, $endpoint, $submission)
                : $this->result($account, $endpoint, $submission, ResultStatus::Success, [SmsStatus::Submitted]);
        } catch (Throwable $e) {
            $this->recordRefused($account, $endpoint, $submission);

            throw $e;
        }

        // Only accepted requests count as sent, as with the real API.
        if (! $result->accepted()) {
            $this->recordRefused($account, $endpoint, $submission);

            return $result;
        }

        $this->submissions[] = $submission;

        foreach ($result->messages as $messageResult) {
            $this->attempted[] = new SentSms($account->name, $endpoint, $messageResult->message, $submission->reference, $messageResult->status);
        }

        return $result;
    }

    /**
     * The next request is refused with this code.
     */
    public function rejectNext(ErrorCode|int $code, ResultStatus $status = ResultStatus::InvalidRequest): self
    {
        $raw = $code instanceof ErrorCode ? $code->value : $code;

        $this->queue[] = fn (Account $a, Endpoint $e, Submission $s) => new SubmitResult(
            $a->name, $e, $s, $status, [], $raw, ErrorCode::tryFrom($raw)
        );

        return $this;
    }

    /**
     * The next request is accepted with these per-message statuses (the last
     * one repeats for the remaining messages).
     */
    public function nextStatuses(SmsStatus ...$statuses): self
    {
        $this->queue[] = fn (Account $a, Endpoint $e, Submission $s) => $this->result($a, $e, $s, ResultStatus::Success, array_values($statuses));

        return $this;
    }

    /**
     * The next request fails with this exception (a TransportException, say).
     */
    public function throwNext(Throwable $exception): self
    {
        $this->queue[] = fn () => throw $exception;

        return $this;
    }

    /**
     * Answer the next request yourself.
     *
     * @param  Closure(Account, Endpoint, Submission): SubmitResult  $responder
     */
    public function respondUsing(Closure $responder): self
    {
        $this->queue[] = $responder;

        return $this;
    }

    /**
     * Messages Vodafone would have queued (status SUBMITTED).
     *
     * @param  (Closure(SentSms): bool)|null  $filter
     * @return list<SentSms>
     */
    public function sent(?Closure $filter = null): array
    {
        $sent = array_values(array_filter($this->attempted, fn (SentSms $sms) => $sms->status->isSubmitted()));

        return $filter === null ? $sent : array_values(array_filter($sent, $filter));
    }

    /**
     * Every message of every request that would have gone to Vodafone, in
     * order: accepted ones whatever their status, and those in a refused or
     * failed request ($accepted false, status Unknown). With checkCredentials,
     * a request that fails the check is not in it (it would not have left).
     *
     * @param  (Closure(SentSms): bool)|null  $filter
     * @return list<SentSms>
     */
    public function attempted(?Closure $filter = null): array
    {
        return $filter === null ? $this->attempted : array_values(array_filter($this->attempted, $filter));
    }

    /**
     * @return list<Submission>
     */
    public function submissions(): array
    {
        return $this->submissions;
    }

    /**
     * @param  (Closure(SentSms): bool)|null  $filter
     */
    public function assertSent(?Closure $filter = null): self
    {
        PHPUnit::assertNotEmpty($this->sent($filter), 'No matching SMS was sent.');

        return $this;
    }

    /**
     * @param  (Closure(SentSms): bool)|null  $filter
     */
    public function assertSentTo(string $number, ?Closure $filter = null): self
    {
        $to = Msisdn::tryNormalize($number, true) ?? $number;
        $matches = $this->sent(fn (SentSms $sms) => $sms->to === $to && ($filter === null || $filter($sms)));

        PHPUnit::assertNotEmpty($matches, "No matching SMS was sent to [{$number}].");

        return $this;
    }

    public function assertNotSentTo(string $number): self
    {
        $to = Msisdn::tryNormalize($number, true) ?? $number;

        PHPUnit::assertEmpty($this->sent(fn (SentSms $sms) => $sms->to === $to), "An SMS was sent to [{$number}].");

        return $this;
    }

    /**
     * @param  (Closure(SentSms): bool)|null  $filter
     */
    public function assertNotSent(?Closure $filter = null): self
    {
        PHPUnit::assertEmpty($this->sent($filter), 'A matching SMS was sent.');

        return $this;
    }

    public function assertSentCount(int $count): self
    {
        $sent = $this->sent();

        PHPUnit::assertCount($count, $sent, sprintf('Expected %d SMS, %d were sent.', $count, count($sent)));

        return $this;
    }

    public function assertNothingSent(): self
    {
        return $this->assertSentCount(0);
    }

    public function assertSentVia(Endpoint $endpoint, ?int $count = null): self
    {
        $matches = $this->sent(fn (SentSms $sms) => $sms->endpoint === $endpoint);

        $count === null
            ? PHPUnit::assertNotEmpty($matches, "No SMS was sent through the {$endpoint->value} interface.")
            : PHPUnit::assertCount($count, $matches, "Expected {$count} SMS through the {$endpoint->value} interface.");

        return $this;
    }

    /**
     * @param  list<SmsStatus>  $statuses
     */
    private function result(Account $account, Endpoint $endpoint, Submission $submission, ResultStatus $status, array $statuses): SubmitResult
    {
        $last = $statuses === [] ? SmsStatus::Submitted : $statuses[count($statuses) - 1];
        $all = [];

        foreach ($submission->messages as $index => $message) {
            $all[] = $statuses[$index] ?? $last;
        }

        return new SubmitResult($account->name, $endpoint, $submission, $status, $all);
    }

    private function recordRefused(Account $account, Endpoint $endpoint, Submission $submission): void
    {
        foreach ($submission->messages as $message) {
            $this->attempted[] = new SentSms($account->name, $endpoint, $message, $submission->reference, SmsStatus::Unknown, accepted: false);
        }
    }
}
