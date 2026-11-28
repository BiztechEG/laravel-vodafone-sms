<?php

namespace BiztechEG\VodafoneSms\Results;

use BiztechEG\VodafoneSms\Data\Submission;
use BiztechEG\VodafoneSms\Enums\Endpoint;
use BiztechEG\VodafoneSms\Enums\ErrorCode;
use BiztechEG\VodafoneSms\Enums\ResultStatus;
use BiztechEG\VodafoneSms\Enums\SmsStatus;

/**
 * Vodafone's answer to one request.
 *
 * accepted(): the request passed (ResultStatus SUCCESS).
 * successful(): it passed and every message was SUBMITTED.
 */
final class SubmitResult
{
    /** @var list<MessageResult> */
    public readonly array $messages;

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
    ) {
        $results = [];

        foreach ($submission->messages as $index => $message) {
            $results[] = new MessageResult($message, $statuses[$index] ?? SmsStatus::Unknown);
        }

        $this->messages = $results;
    }

    public function accepted(): bool
    {
        return $this->status === ResultStatus::Success;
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
}
