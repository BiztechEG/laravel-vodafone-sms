<?php

namespace BiztechEG\VodafoneSms;

use BiztechEG\VodafoneSms\Accounts\Account;
use BiztechEG\VodafoneSms\Contracts\Transport;
use BiztechEG\VodafoneSms\Data\SmsMessage;
use BiztechEG\VodafoneSms\Data\Submission;
use BiztechEG\VodafoneSms\Enums\Endpoint;
use BiztechEG\VodafoneSms\Enums\ErrorCode;
use BiztechEG\VodafoneSms\Enums\ResultStatus;
use BiztechEG\VodafoneSms\Events\AccountSuspended;
use BiztechEG\VodafoneSms\Events\SmsRequestRejected;
use BiztechEG\VodafoneSms\Events\SmsSubmitted;
use BiztechEG\VodafoneSms\Exceptions\InvalidMessageException;
use BiztechEG\VodafoneSms\Exceptions\RequestRejectedException;
use BiztechEG\VodafoneSms\Exceptions\SenderNotAllowedException;
use BiztechEG\VodafoneSms\Exceptions\TransportException;
use BiztechEG\VodafoneSms\Exceptions\UnknownOutcomeException;
use BiztechEG\VodafoneSms\Results\CampaignChunk;
use BiztechEG\VodafoneSms\Results\CampaignResult;
use BiztechEG\VodafoneSms\Results\SubmitResult;
use BiztechEG\VodafoneSms\Support\Msisdn;
use BiztechEG\VodafoneSms\Support\SafeLog;
use BiztechEG\VodafoneSms\Support\TextInfo;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Str;

/**
 * Sends through one account. Get one from VodafoneSms::account('name'); the
 * facade's own send(), campaign() and so on use the default account.
 *
 *     VodafoneSms::send('01012345678', 'Your code is 4821');
 *     VodafoneSms::account('marketing')->sender('promo')->campaign($numbers, 'Sale ends tonight');
 *
 * A gateway holds the Account it was made for (credentials, senders, limits
 * such as max_segments) as it was then; ask VodafoneSms::account() again to
 * see a changed account. The package options (notification.max_messages,
 * campaign.*), the log channel, the events and the driver are read on every
 * send.
 */
final class Gateway
{
    /**
     * Characters no handset shows: C0 controls other than tab, newline and
     * carriage return, DEL, and the C1 controls, plus U+FFFE and U+FFFF,
     * which XML 1.0 cannot carry at all (one of them would break the whole
     * request, and in a campaign the whole chunk).
     */
    private const UNSENDABLE = '/[\x{00}-\x{08}\x{0B}\x{0C}\x{0E}-\x{1F}\x{7F}-\x{9F}\x{FFFE}\x{FFFF}]/u';

    /**
     * @param  Closure(): Transport  $transport  resolved on every send, so a fake swapped in later is used
     * @param  Closure(): Dispatcher  $events  resolved on every send, so Event::fake() after this point still applies
     * @param  Closure(): SafeLog  $log  resolved on every send
     * @param  Closure(): array{notification_max: int, chunk_size: int, dedupe: bool, auto_reference: bool}  $options  read on every send
     */
    public function __construct(
        private readonly Account $account,
        private readonly Closure $transport,
        private readonly Closure $events,
        private readonly Closure $log,
        private readonly Closure $options,
        private readonly ?string $sender = null,
    ) {}

    public function account(): Account
    {
        return $this->account;
    }

    /**
     * The same gateway with another sender: an alias from the account's
     * senders map, or one of its sender names. Checked right away.
     */
    public function sender(string $sender): self
    {
        $this->account->resolveSender($sender);

        return new self($this->account, $this->transport, $this->events, $this->log, $this->options, $sender);
    }

    /**
     * A notification send (OTP, alert, receipt): one text to one number, or to
     * a handful of numbers (notification.max_messages).
     *
     * @param  string|list<string>  $to
     *
     * @throws InvalidMessageException|RequestRejectedException|TransportException
     */
    public function send(string|array $to, string $text, ?string $reference = null): SubmitResult
    {
        $messages = array_map(fn (string $number) => new SmsMessage($number, $text), (array) $to);

        return $this->sendMany($messages, $reference);
    }

    /**
     * A notification send of different messages in one request.
     *
     * @param  iterable<SmsMessage>  $messages
     *
     * @throws InvalidMessageException|RequestRejectedException|TransportException
     */
    public function sendMany(iterable $messages, ?string $reference = null): SubmitResult
    {
        $submission = $this->prepare($messages, $reference);
        $max = $this->options()['notification_max'];

        if ($submission->count() > $max) {
            throw new InvalidMessageException(sprintf(
                'A notification send may carry at most %d messages (%d given). Use campaign() for bulk sends: '
                .'Vodafone suspends accounts that send campaigns through the notification interface.',
                $max,
                $submission->count(),
            ));
        }

        return $this->dispatch(Endpoint::Notification, $submission);
    }

    /**
     * A campaign: the same text to many numbers (pass $text), or a list of
     * SmsMessage objects. Split into requests of campaign.chunk_size; invalid
     * messages and repeats are dropped and reported, not thrown.
     *
     * The remaining chunks are skipped after an authentication, account or
     * interface error, 9001 (MaxSms), a rejection without a known code, a
     * transport error, a SUSPENDED answer, or a chunk refused entirely by the
     * rate limit. CampaignResult::unsent() lists what can be
     * sent again later.
     *
     * @param  iterable<string|int|\Stringable|SmsMessage>  $recipients  numbers (an int from a numeric
     *                                                                   column is fine) or messages
     */
    public function campaign(iterable $recipients, ?string $text = null, ?string $reference = null): CampaignResult
    {
        $prepared = [];
        $invalid = [];
        $seen = [];
        $duplicates = 0;

        foreach ($recipients as $recipient) {
            if (is_string($recipient) || is_int($recipient) || $recipient instanceof \Stringable) {
                if ($text === null) {
                    throw new InvalidMessageException('campaign() needs a text when the recipients are plain numbers.');
                }

                $recipient = new SmsMessage((string) $recipient, $text);
            }

            if (! $recipient instanceof SmsMessage) {
                throw new InvalidMessageException(sprintf(
                    'campaign() takes numbers (string or int) or SmsMessage objects, %s given.',
                    get_debug_type($recipient),
                ));
            }

            try {
                $message = $this->prepareMessage($recipient);
            } catch (SenderNotAllowedException $e) {
                // A sender the account does not have fails every message alike.
                throw $e;
            } catch (InvalidMessageException $e) {
                $invalid[] = ['message' => $recipient, 'reason' => $e->getMessage()];

                continue;
            }

            if ($this->options()['dedupe']) {
                $key = $message->to."\0".$message->sender."\0".$message->text;

                if (isset($seen[$key])) {
                    $duplicates++;

                    continue;
                }

                $seen[$key] = true;
            }

            $prepared[] = $message;
        }

        $reference = $this->reference($reference);
        $batches = array_chunk($prepared, max(1, min(1000, $this->options()['chunk_size'])));
        $chunks = [];
        $stop = false;

        foreach ($batches as $index => $batch) {
            $chunkReference = $reference !== null && count($batches) > 1 ? $reference.'-'.($index + 1) : $reference;
            $submission = new Submission(array_values($batch), $chunkReference);

            if ($stop) {
                $chunks[] = new CampaignChunk($index, $submission, skipped: true);

                continue;
            }

            try {
                $result = $this->dispatch(Endpoint::Campaign, $submission);
                $chunks[] = new CampaignChunk($index, $submission, $result);
                // A suspended account, or a rate limit that refused a whole
                // chunk, refuses the next chunk too: stop hammering it.
                $stop = $result->suspended() || self::rateLimited($result);
            } catch (RequestRejectedException $e) {
                $chunks[] = new CampaignChunk($index, $submission, $e->result, $e);
                $stop = self::repeatsForEveryChunk($e);
            } catch (TransportException $e) {
                $chunks[] = new CampaignChunk($index, $submission, error: $e);
                $stop = true;
            }
        }

        $result = new CampaignResult($this->account->name, $chunks, $duplicates, $invalid);

        $this->log()->info('campaign', [
            'account' => $this->account->name,
            'chunks' => count($chunks),
            'count' => $result->total(),
            'submitted' => $result->submittedCount(),
            'duplicates' => $duplicates,
            'error' => count($invalid) > 0 ? count($invalid).' invalid' : null,
        ]);

        return $result;
    }

    /**
     * One request to the endpoint you choose, exactly as given (no chunking,
     * no notification limit). Messages are still validated.
     *
     * @param  iterable<SmsMessage>  $messages
     */
    public function submit(Endpoint $endpoint, iterable $messages, ?string $reference = null): SubmitResult
    {
        return $this->dispatch($endpoint, $this->prepare($messages, $reference));
    }

    /**
     * Validates and normalizes messages into a submission without sending it:
     * numbers normalized, senders resolved, text checked.
     *
     * @param  iterable<SmsMessage>  $messages
     *
     * @throws InvalidMessageException
     */
    public function prepare(iterable $messages, ?string $reference = null): Submission
    {
        $prepared = [];

        foreach ($messages as $message) {
            $prepared[] = $this->prepareMessage($message);
        }

        if ($prepared === []) {
            throw new InvalidMessageException('There is no message to send.');
        }

        if (count($prepared) > 1000) {
            throw new InvalidMessageException('Vodafone accepts at most 1000 messages per request; use campaign().');
        }

        return new Submission($prepared, $this->reference($reference));
    }

    public function analyze(string $text): TextInfo
    {
        return TextInfo::analyze($text);
    }

    private function prepareMessage(SmsMessage $message): SmsMessage
    {
        $text = $message->text;

        if (trim($text) === '') {
            throw new InvalidMessageException('The SMS text is empty.');
        }

        if (! mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidMessageException('The SMS text is not valid UTF-8.');
        }

        if (preg_match(self::UNSENDABLE, $text)) {
            throw new InvalidMessageException('The SMS text contains control characters or non-characters.');
        }

        $max = $this->account->maxSegments;

        if ($max !== null) {
            $info = TextInfo::analyze($text);

            if ($info->segments > $max) {
                throw new InvalidMessageException(sprintf(
                    'The SMS text needs %d segments (%d %s characters); the limit is %d (max_segments).',
                    $info->segments,
                    $info->length,
                    $info->isUnicode() ? 'Unicode' : 'GSM',
                    $max,
                ));
            }
        }

        return new SmsMessage(
            Msisdn::normalize($message->to, $this->account->allowInternational),
            $text,
            $this->account->resolveSender($message->sender ?? $this->sender),
        );
    }

    /**
     * A rejection every later chunk would get too: a credentials, account or
     * interface problem, a MaxSms below the chunk size (9001), or an answer
     * this package cannot place. Only a rejection known to be about this
     * chunk's content (a bad number, say) lets the campaign go on.
     */
    private static function repeatsForEveryChunk(RequestRejectedException $e): bool
    {
        $category = $e->category();

        return $category === null
            || $category->needsAttention()
            || $e->errorCode() === ErrorCode::TooManyMessages
            || $e->result->status === ResultStatus::InaccessibleInterface;
    }

    private static function rateLimited(SubmitResult $result): bool
    {
        foreach ($result->messages as $message) {
            if (! $message->status->isRetryable()) {
                return false;
            }
        }

        return $result->messages !== [];
    }

    private function reference(?string $reference): ?string
    {
        $reference = $reference === null ? null : trim($reference);

        if ($reference === null || $reference === '') {
            return $this->options()['auto_reference'] ? (string) Str::ulid() : null;
        }

        if (! mb_check_encoding($reference, 'UTF-8') || preg_match('/[\x{00}-\x{1F}]/u', $reference) || preg_match(self::UNSENDABLE, $reference)) {
            throw new InvalidMessageException('The reference contains control characters, non-characters or invalid UTF-8.');
        }

        return $reference;
    }

    private function dispatch(Endpoint $endpoint, Submission $submission): SubmitResult
    {
        $context = [
            'account' => $this->account->name,
            'endpoint' => $endpoint,
            'count' => $submission->count(),
            'reference' => $submission->reference,
        ];

        try {
            $result = ($this->transport)()->submit($this->account, $endpoint, $submission);
        } catch (TransportException $e) {
            $this->log()->warning('transport-failed', $context + ['http_status' => $e->httpStatus]);

            throw $e;
        }

        $context += ['status' => $result->status, 'code' => $result->quotableCode()];

        if ($result->outcomeUnknown()) {
            $this->log()->warning('unknown-outcome', $context);

            throw new UnknownOutcomeException($result);
        }

        if (! $result->accepted()) {
            $this->log()->warning('rejected', $context);
            $this->fire(new SmsRequestRejected($result));

            throw RequestRejectedException::for($result);
        }

        $this->log()->info('submitted', $context + ['submitted' => $result->submittedCount()]);

        if ($result->suspended()) {
            $this->log()->warning('suspended', $context);
            $this->fire(new AccountSuspended($result));
        }

        $this->fire(new SmsSubmitted($result));

        return $result;
    }

    /**
     * The log runs after Vodafone has answered, so a channel that cannot even
     * be built must not fail the send either: it is replaced by no logging.
     * vodafone-sms:doctor reports a log_channel that does not exist.
     */
    private function log(): SafeLog
    {
        try {
            return ($this->log)();
        } catch (\Throwable) {
            return new SafeLog(null);
        }
    }

    /**
     * @return array{notification_max: int, chunk_size: int, dedupe: bool, auto_reference: bool}
     */
    private function options(): array
    {
        return ($this->options)();
    }

    /**
     * Events fire after Vodafone has answered, so a listener that throws must
     * not turn a delivered SMS into an exception (a caller would retry and
     * send it twice) or lose the rest of a campaign. Its exception is
     * reported to the app's handler instead, and a handler that throws in
     * turn is ignored for the same reason (SafeLog never throws).
     */
    private function fire(object $event): void
    {
        try {
            ($this->events)()->dispatch($event);
        } catch (\Throwable $e) {
            $this->log()->warning('listener-failed', ['error' => $e::class]);

            try {
                report($e);
            } catch (\Throwable) {
                // Nothing more can be done without risking the send.
            }
        }
    }
}
