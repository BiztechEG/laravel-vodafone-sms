<?php

namespace BiztechEG\VodafoneSms\Events\Concerns;

use BiztechEG\VodafoneSms\Results\SubmitResult;

/**
 * A listener in the same process gets the full result, texts included. A
 * queued listener gets it with every SMS text blanked: an OTP must not sit
 * in the jobs table or in Redis. Recorders that json_encode the event
 * (Telescope, Monolog) get SubmitResult::jsonSerialize(): metadata only.
 */
trait SerializesWithoutTexts
{
    /**
     * @return array{result: SubmitResult}
     */
    public function __serialize(): array
    {
        return ['result' => $this->result->withoutTexts()];
    }

    /**
     * @param  array{result: SubmitResult}  $data
     */
    public function __unserialize(array $data): void
    {
        $this->result = $data['result'];
    }
}
