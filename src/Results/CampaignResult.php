<?php

namespace BiztechEG\VodafoneSms\Results;

use BiztechEG\VodafoneSms\Data\SmsMessage;
use Throwable;

/**
 * The outcome of a campaign, which may span several requests (chunks).
 *
 * A campaign does not throw when one chunk fails: each chunk records its own
 * result or error, so you can see what went out. After an authentication or
 * account error, or a transport error (where it is unknown whether the chunk
 * went out), the remaining chunks are not sent and are marked skipped.
 * Call throw() to turn the first error into an exception.
 */
final class CampaignResult
{
    /**
     * @param  list<CampaignChunk>  $chunks
     * @param  list<array{message: SmsMessage, reason: string}>  $invalid
     */
    public function __construct(
        public readonly string $account,
        public readonly array $chunks,
        /** Messages dropped because the same number and text were listed more than once. */
        public readonly int $duplicates = 0,
        /** Messages refused before sending (bad number, empty or too long text), with the reason. */
        public readonly array $invalid = [],
    ) {}

    /**
     * Every chunk was accepted and every message in it SUBMITTED. Invalid
     * messages dropped before sending do not count against it; see $invalid.
     */
    public function successful(): bool
    {
        foreach ($this->chunks as $chunk) {
            if ($chunk->result === null || ! $chunk->result->successful()) {
                return false;
            }
        }

        return $this->chunks !== [];
    }

    public function total(): int
    {
        return array_sum(array_map(fn (CampaignChunk $c) => $c->submission->count(), $this->chunks));
    }

    public function submittedCount(): int
    {
        return array_sum(array_map(fn (CampaignChunk $c) => $c->result?->submittedCount() ?? 0, $this->chunks));
    }

    public function notSubmittedCount(): int
    {
        return $this->total() - $this->submittedCount();
    }

    /**
     * @return list<MessageResult>
     */
    public function failed(): array
    {
        $failed = [];

        foreach ($this->chunks as $chunk) {
            if ($chunk->result !== null) {
                array_push($failed, ...$chunk->result->failed());
            }
        }

        return $failed;
    }

    /**
     * @return list<CampaignChunk>
     */
    public function failedChunks(): array
    {
        return array_values(array_filter($this->chunks, fn (CampaignChunk $c) => $c->error !== null || $c->skipped));
    }

    public function firstError(): ?Throwable
    {
        foreach ($this->chunks as $chunk) {
            if ($chunk->error !== null) {
                return $chunk->error;
            }
        }

        return null;
    }

    /**
     * @throws Throwable the first chunk's error, if any chunk failed
     */
    public function throw(): self
    {
        $error = $this->firstError();

        if ($error !== null) {
            throw $error;
        }

        return $this;
    }
}
