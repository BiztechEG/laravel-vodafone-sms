<?php

namespace BiztechEG\VodafoneSms\Results;

use BiztechEG\VodafoneSms\Data\SmsMessage;
use BiztechEG\VodafoneSms\Data\Submission;
use BiztechEG\VodafoneSms\Enums\Endpoint;
use BiztechEG\VodafoneSms\Enums\ErrorCode;
use BiztechEG\VodafoneSms\Enums\ResultStatus;
use BiztechEG\VodafoneSms\Enums\SmsStatus;
use BiztechEG\VodafoneSms\Support\Msisdn;
use JsonSerializable;

/**
 * Vodafone's answer to one request.
 *
 * accepted(): the request passed: ResultStatus SUCCESS, or a ResultStatus
 * this version does not know that still came with per-message SMSStatus
 * values (those say what happened; treating it as refused would invite a
 * retry that sends the messages twice).
 * successful(): it passed and every message was SUBMITTED.
 * outcomeUnknown(): a ResultStatus this version does not know, with neither
 * SMSStatus values nor an error code, so it may or may not have been sent.
 *
 * json_encode() gives metadata only (masked numbers, no texts), so a result
 * that reaches a log or a recorder such as Telescope leaks no OTP.
 * serialize() blanks every SMS text, so a result never carries one into a
 * queue, a cache or a session, in an event for a queued listener included.
 * In-process code sees the texts. An exception that holds a result is another
 * matter: its PHP trace may hold the text as a call argument (see
 * VodafoneSmsException), so queue $e->result, not $e.
 */
final class SubmitResult implements JsonSerializable
{
    /** @var list<MessageResult> */
    public readonly array $messages;

    private readonly bool $answeredPerMessage;

    /**
     * @param  list<SmsStatus>  $statuses  one per message, in request order
     */
    public function __construct(
        public readonly string $account,
        public readonly Endpoint $endpoint,
        public readonly Submission $submission,
        public readonly ResultStatus $status,
        array $statuses = [],
        /** The numeric code from <Description>, when there was one. */
        public readonly ?int $rawCode = null,
        /** The code as a known enum case; null when absent or not known to this version. */
        public readonly ?ErrorCode $errorCode = null,
        /** ResultStatus as Vodafone wrote it, kept for a value $status maps to Unknown. */
        public readonly ?string $rawStatus = null,
    ) {
        $this->answeredPerMessage = $statuses !== [];

        $results = [];

        foreach ($submission->messages as $index => $message) {
            $results[] = new MessageResult($message, $statuses[$index] ?? SmsStatus::Unknown);
        }

        $this->messages = $results;
    }

    public function accepted(): bool
    {
        return $this->status === ResultStatus::Success
            || ($this->status === ResultStatus::Unknown && $this->answeredPerMessage);
    }

    /**
     * The raw ResultStatus fit to quote in a message or a log: only when it
     * looks like a status (capital letters and underscores, as Vodafone's
     * are). Anything else is not repeated, since it could be anything, an
     * echoed text or number included.
     */
    public function quotableRawStatus(): ?string
    {
        return $this->rawStatus !== null && preg_match('/^[A-Z][A-Z_]{0,39}$/', $this->rawStatus) === 1
            ? $this->rawStatus
            : null;
    }

    public function outcomeUnknown(): bool
    {
        return $this->status === ResultStatus::Unknown && ! $this->answeredPerMessage && $this->rawCode === null;
    }

    public function successful(): bool
    {
        if (! $this->accepted() || $this->messages === []) {
            return false;
        }

        foreach ($this->messages as $result) {
            if (! $result->submitted()) {
                return false;
            }
        }

        return true;
    }

    public function first(): ?MessageResult
    {
        return $this->messages[0] ?? null;
    }

    /**
     * @return list<MessageResult>
     */
    public function submitted(): array
    {
        return array_values(array_filter($this->messages, fn (MessageResult $r) => $r->submitted()));
    }

    /**
     * @return list<MessageResult>
     */
    public function failed(): array
    {
        return array_values(array_filter($this->messages, fn (MessageResult $r) => ! $r->submitted()));
    }

    public function submittedCount(): int
    {
        return count($this->submitted());
    }

    public function hasStatus(SmsStatus $status): bool
    {
        foreach ($this->messages as $result) {
            if ($result->status === $status) {
                return true;
            }
        }

        return false;
    }

    public function suspended(): bool
    {
        return $this->hasStatus(SmsStatus::Suspended);
    }

    /**
     * The same result with every SMS text blanked (numbers, senders and
     * statuses kept), for anything that leaves the process.
     */
    public function withoutTexts(): self
    {
        $messages = array_map(
            fn (SmsMessage $message) => new SmsMessage($message->to, '', $message->sender),
            $this->submission->messages,
        );

        return new self(
            $this->account,
            $this->endpoint,
            new Submission($messages, $this->submission->reference),
            $this->status,
            $this->answeredPerMessage ? array_map(fn (MessageResult $result) => $result->status, $this->messages) : [],
            $this->rawCode,
            $this->errorCode,
            $this->rawStatus,
        );
    }

    /**
     * @return array{account: string, endpoint: Endpoint, submission: Submission, status: ResultStatus, statuses: list<SmsStatus>, rawCode: int|null, errorCode: ErrorCode|null, rawStatus: string|null}
     */
    public function __serialize(): array
    {
        return [
            'account' => $this->account,
            'endpoint' => $this->endpoint,
            'submission' => $this->withoutTexts()->submission,
            'status' => $this->status,
            'statuses' => $this->answeredPerMessage ? array_map(fn (MessageResult $result) => $result->status, $this->messages) : [],
            'rawCode' => $this->rawCode,
            'errorCode' => $this->errorCode,
            'rawStatus' => $this->rawStatus,
        ];
    }

    /**
     * @param  array{account: string, endpoint: Endpoint, submission: Submission, status: ResultStatus, statuses: list<SmsStatus>, rawCode: int|null, errorCode: ErrorCode|null, rawStatus: string|null}  $data
     */
    public function __unserialize(array $data): void
    {
        $this->__construct(
            $data['account'],
            $data['endpoint'],
            $data['submission'],
            $data['status'],
            $data['statuses'],
            $data['rawCode'],
            $data['errorCode'],
            $data['rawStatus'],
        );
    }

    /**
     * @return array{account: string, endpoint: string, status: string, code: int|null, reference: string|null, count: int, submitted: int, messages: list<array{to: string, sender: string|null, status: string}>}
     */
    public function jsonSerialize(): array
    {
        return [
            'account' => $this->account,
            'endpoint' => $this->endpoint->value,
            'status' => $this->status->value,
            'code' => $this->rawCode,
            'reference' => $this->submission->reference,
            'count' => count($this->messages),
            'submitted' => $this->submittedCount(),
            'messages' => array_map(fn (MessageResult $result) => [
                'to' => Msisdn::mask($result->message->to),
                'sender' => $result->message->sender,
                'status' => $result->status->value,
            ], $this->messages),
        ];
    }
}
