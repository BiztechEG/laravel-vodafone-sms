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
 */
final class VodafoneSmsFake implements Transport
{
    /** @var list<SentSms> */
    private array $sent = [];

    /** @var list<Submission> */
    private array $submissions = [];

    /** @var list<Closure(Account, Endpoint, Submission): SubmitResult> */
    private array $queue = [];

    public function submit(Account $account, Endpoint $endpoint, Submission $submission): SubmitResult
    {
        $responder = array_shift($this->queue);
        $result = $responder !== null
            ? $responder($account, $endpoint, $submission)
            : $this->result($account, $endpoint, $submission, ResultStatus::Success, [SmsStatus::Submitted]);

        // Only accepted requests count as sent, as with the real API.
        if ($result->accepted()) {
            $this->submissions[] = $submission;

            foreach ($result->messages as $messageResult) {
                $this->sent[] = new SentSms($account->name, $endpoint, $messageResult->message, $submission->reference, $messageResult->status);
            }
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
     * @return list<SentSms>
     */
    public function sent(?Closure $filter = null): array
    {
        return $filter === null ? $this->sent : array_values(array_filter($this->sent, $filter));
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
        PHPUnit::assertCount($count, $this->sent, sprintf('Expected %d SMS, %d were sent.', $count, count($this->sent)));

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
}
