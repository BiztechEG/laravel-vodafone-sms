<?php

namespace BiztechEG\VodafoneSms\Results;

use BiztechEG\VodafoneSms\Data\Submission;
use BiztechEG\VodafoneSms\Exceptions\RequestRejectedException;
use Throwable;

final class CampaignChunk
{
    public function __construct(
        public readonly int $index,
        public readonly Submission $submission,
        public readonly ?SubmitResult $result = null,
        public readonly ?Throwable $error = null,
        /**
         * Not sent: an earlier chunk failed in a way every later chunk would
         * (authentication or account error, suspension, rate limit), or with
         * a transport error that leaves it unknown whether it went out.
         */
        public readonly bool $skipped = false,
    ) {}

    public function rejection(): ?RequestRejectedException
    {
        return $this->error instanceof RequestRejectedException ? $this->error : null;
    }
}
