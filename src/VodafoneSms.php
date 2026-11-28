<?php

namespace BiztechEG\VodafoneSms;

use BiztechEG\VodafoneSms\Accounts\Account;
use BiztechEG\VodafoneSms\Accounts\AccountRepository;
use BiztechEG\VodafoneSms\Contracts\Transport;
use BiztechEG\VodafoneSms\Data\SmsMessage;
use BiztechEG\VodafoneSms\Data\Submission;
use BiztechEG\VodafoneSms\Enums\Endpoint;
use BiztechEG\VodafoneSms\Results\CampaignResult;
use BiztechEG\VodafoneSms\Results\SubmitResult;
use BiztechEG\VodafoneSms\Support\Msisdn;
use BiztechEG\VodafoneSms\Support\SafeLog;
use BiztechEG\VodafoneSms\Support\TextInfo;
use BiztechEG\VodafoneSms\Testing\VodafoneSmsFake;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * The entry point behind the VodafoneSms facade. Calls it does not define
 * (send, sendMany, campaign, submit, prepare, sender) go to the default
 * account's gateway.
 *
 * @method SubmitResult send(string|list<string> $to, string $text, ?string $reference = null)
 * @method SubmitResult sendMany(iterable<SmsMessage> $messages, ?string $reference = null)
 * @method CampaignResult campaign(iterable<string|int|\Stringable|SmsMessage> $recipients, ?string $text = null, ?string $reference = null)
 * @method SubmitResult submit(Endpoint $endpoint, iterable<SmsMessage> $messages, ?string $reference = null)
 * @method Submission prepare(iterable<SmsMessage> $messages, ?string $reference = null)
 * @method Gateway sender(string $sender)
 */
class VodafoneSms
{
    private ?Transport $override = null;

    /**
     * Everything but the account repository is read when it is used, so a
     * config change or Event::fake() after the first send still applies.
     *
     * @param  Closure(): Transport  $transportFactory  builds the transport the "driver" setting names
     * @param  Closure(): Dispatcher  $events
     * @param  Closure(): SafeLog  $log
     * @param  Closure(): array{notification_max: int, chunk_size: int, dedupe: bool, auto_reference: bool}  $options
     */
    public function __construct(
        private readonly AccountRepository $accounts,
        private readonly Closure $transportFactory,
        private readonly Closure $events,
        private readonly Closure $log,
        private readonly Closure $options,
    ) {}

    /**
     * A gateway for a named account (from config, or from the resolver set
     * with resolveAccountsUsing()). null = the default account.
     */
    public function account(?string $name = null): Gateway
    {
        return $this->gateway($this->accounts->get($name));
    }

    /**
     * A gateway for an account built on the spot from an array with the same
     * keys as a config entry. Handy when credentials live in a database.
     *
     * @param  array<string, mixed>  $config
     */
    public function using(#[\SensitiveParameter] array $config, string $name = 'runtime'): Gateway
    {
        return $this->gateway($this->accounts->make($name, $config));
    }

    /**
     * Look accounts that are not in config up elsewhere. The callback gets the
     * account name and returns a config-shaped array, or null.
     *
     * @param  (Closure(string): (array<string, mixed>|null))|null  $resolver
     */
    public function resolveAccountsUsing(?Closure $resolver): void
    {
        $this->accounts->resolveUsing($resolver);
    }

    public function accounts(): AccountRepository
    {
        return $this->accounts;
    }

    /**
     * Swap the transport for a fake that records sends and answers SUCCESS
     * (or what you script). Validation, normalization and events still run.
     * With $checkCredentials, a missing or malformed credential fails as it
     * would in production.
     */
    public function fake(bool $checkCredentials = false): VodafoneSmsFake
    {
        $fake = new VodafoneSmsFake($checkCredentials);
        $this->override = $fake;

        return $fake;
    }

    public function useTransport(?Transport $transport): void
    {
        $this->override = $transport;
    }

    public function transport(): Transport
    {
        return $this->override ?? ($this->transportFactory)();
    }

    public function analyze(string $text): TextInfo
    {
        return TextInfo::analyze($text);
    }

    public function normalize(string $number, bool $allowInternational = false): string
    {
        return Msisdn::normalize($number, $allowInternational);
    }

    /**
     * @param  array<int, mixed>  $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->account()->{$method}(...$arguments);
    }

    private function gateway(Account $account): Gateway
    {
        return new Gateway($account, fn () => $this->transport(), $this->events, ($this->log)(), ($this->options)());
    }
}
