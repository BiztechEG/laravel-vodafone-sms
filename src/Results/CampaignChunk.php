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
        /** Not sent because an earlier chunk failed in a way every chunk would. */
        public readonly bool $skipped = false,
    ) {}

    public function rejection(): ?RequestRejectedException
    {
        return $this->error instanceof RequestRejectedException ? $this->error : null;
    }
}
