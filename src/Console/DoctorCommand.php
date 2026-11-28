<?php

namespace BiztechEG\VodafoneSms\Console;

use BiztechEG\VodafoneSms\Accounts\Account;
use BiztechEG\VodafoneSms\Accounts\AccountRepository;
use BiztechEG\VodafoneSms\VodafoneSms;
use Illuminate\Console\Command;
use Illuminate\Log\Logger;
use Illuminate\Log\LogManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Checks the configuration without sending anything or printing a secret.
 */
final class DoctorCommand extends Command
{
    protected $signature = 'vodafone-sms:doctor {--account=* : Check only these accounts (default: every configured account)}';

    protected $description = 'Check the Vodafone SMS configuration (sends nothing)';

    private int $failures = 0;

    private int $warnings = 0;

    public function handle(VodafoneSms $sms): int
    {
        $this->failures = $this->warnings = 0;
        $config = (array) config('vodafone-sms', []);
        $driver = (string) ($config['driver'] ?? 'vodafone');

        $this->line('<options=bold>General</>');

        match (true) {
            $driver === 'vodafone' => $this->pass('driver: vodafone (sends for real)'),
            $driver === 'log' && $this->laravel->environment('production') => $this->problem('driver is "log" in production: nothing is sent'),
            $driver === 'log' => $this->caution('driver: log (nothing is sent; messages go to the log)'),
            default => $this->problem("driver [{$driver}] is unknown: use vodafone or log"),
        };

        $chunk = (int) ($config['campaign']['chunk_size'] ?? 1000);
        $chunk >= 1 && $chunk <= 1000
            ? $this->pass("campaign chunk size: {$chunk}")
            : $this->problem("campaign.chunk_size {$chunk} is outside 1..1000 (it will be clamped)");

        $notificationMax = (int) ($config['notification']['max_messages'] ?? 10);
        $notificationMax <= 50
            ? $this->pass("notification max messages per request: {$notificationMax}")
            : $this->caution("notification.max_messages is {$notificationMax}: bulk traffic on the notification interface gets the account suspended");

        $this->checkLogChannel($config['log_channel'] ?? null);

        $repository = $sms->accounts();
        $names = (array) $this->option('account') ?: $repository->configured();

        if ($names === []) {
            $this->problem('no account is configured (vodafone-sms.accounts)');
        }

        if (! in_array($repository->defaultName(), $repository->configured(), true)) {
            $this->caution("the default account [{$repository->defaultName()}] is not in config (fine only if a resolver provides it)");
        }

        foreach ($names as $name) {
            $this->checkAccount($repository, (string) $name, $driver);
        }

        $this->newLine();

        if ($this->failures > 0) {
            $this->error("{$this->failures} problem(s), {$this->warnings} warning(s).");

            return self::FAILURE;
        }

        $this->info("No problems found, {$this->warnings} warning(s).");

        return self::SUCCESS;
    }

    private function checkAccount(AccountRepository $repository, string $name, string $driver): void
    {
        $this->newLine();
        $this->line("<options=bold>Account [{$name}]</>");

        try {
            $account = $repository->get($name);
        } catch (Throwable $e) {
            $this->problem($e->getMessage());

            return;
        }

        $needsSecrets = $driver === 'vodafone';

        $this->checkSecret($account, 'account_id', fn () => $account->accountId(), $needsSecrets, function (string $id) {
            ctype_digit($id) ? $this->pass('account_id is set') : $this->caution('account_id is set but is not numeric');
        });
        $this->checkSecret($account, 'password', fn () => $account->password(), $needsSecrets);
        $this->checkSecret($account, 'secret', fn () => $account->secret(), $needsSecrets, function (string $secret) use ($account) {
            $this->pass('secret is set');

            if ($account->keyMode === 'hex' && (strlen($secret) % 2 !== 0 || ! ctype_xdigit($secret))) {
                $this->problem('key_mode is hex but the secret is not a hex string');
            }
        });

        $this->pass("key_mode: {$account->keyMode}");

        $host = (string) parse_url($account->baseUrl, PHP_URL_HOST);
        $host === 'e3len.vodafone.com.eg'
            ? $this->pass("base_url host: {$host}")
            : $this->caution("base_url host is {$host}, not e3len.vodafone.com.eg");

        $names = array_values(array_unique($account->senders));

        if ($names === []) {
            $this->caution('no senders listed: any sender name will be accepted and Vodafone will refuse unknown ones (9034)');
        } else {
            $this->pass('senders: '.implode(', ', array_map(
                fn ($alias, $sender) => $alias === $sender ? $sender : "{$alias} => {$sender}",
                array_keys($account->senders),
                $account->senders,
            )));

            foreach ($names as $sender) {
                if (mb_strlen($sender) > 11 && ! ctype_digit($sender)) {
                    $this->caution("sender [{$sender}] is longer than 11 characters; alphanumeric sender IDs usually are not");
                }
            }
        }

        try {
            $this->pass('default sender: '.$account->defaultSenderName());
        } catch (Throwable $e) {
            $this->problem($e->getMessage());
        }

        $this->pass('international numbers: '.($account->allowInternational ? 'allowed' : 'refused'));
        $this->pass('max segments per message: '.($account->maxSegments ?? 'no limit'));
    }

    /**
     * @param  callable(): string  $read
     * @param  (callable(string): void)|null  $then
     */
    private function checkSecret(Account $account, string $key, callable $read, bool $required, ?callable $then = null): void
    {
        try {
            $value = $read();
        } catch (Throwable) {
            $required
                ? $this->problem("{$key} is not set")
                : $this->caution("{$key} is not set (fine for the log driver)");

            return;
        }

        $then === null ? $this->pass("{$key} is set") : $then($value);
    }

    /**
     * Laravel's LogManager answers a channel it cannot build with its
     * emergency logger instead of an error, and the package ignores a channel
     * that throws, so a broken log_channel would otherwise go unnoticed. The
     * channel is therefore built here the way LogManager::get() builds it,
     * resolve() then its taps, without that fallback (and each member of a
     * stack on its own, since a stack falls back member by member; a member
     * is taken as Laravel takes it: a logger as it is, a name untrimmed). A
     * channel already built at runtime, with Log::build() say, is fine.
     */
    private function checkLogChannel(mixed $channel): void
    {
        if (! is_string($channel) || $channel === '') {
            $this->pass('log channel: none (sends are not logged)');

            return;
        }

        $error = $this->logChannelError($this->laravel->make('log'), $channel, []);

        $error === null
            ? $this->pass("log channel: {$channel}")
            : $this->problem("log_channel [{$channel}]: {$error}; nothing would be logged");
    }

    /**
     * @param  list<string>  $stack  the stacks being checked, to catch one that contains itself
     */
    private function logChannelError(mixed $manager, string $channel, array $stack): ?string
    {
        if ($manager instanceof LogManager && array_key_exists($channel, $manager->getChannels())) {
            return null;
        }

        $config = config("logging.channels.{$channel}");

        if (! is_array($config)) {
            return trim($channel) !== $channel && is_array(config('logging.channels.'.trim($channel)))
                ? "[{$channel}] is not in logging.channels (Laravel does not trim the spaces around a stack member)"
                : "[{$channel}] is not in logging.channels";
        }

        if (in_array($channel, $stack, true)) {
            return "the stack [{$channel}] contains itself";
        }

        if (($config['driver'] ?? null) === 'stack') {
            $members = $config['channels'] ?? [];
            $members = is_string($members) ? explode(',', $members) : (is_array($members) ? $members : []);

            foreach ($members as $member) {
                if ($member instanceof LoggerInterface) {
                    continue;
                }

                if (! is_string($member)) {
                    return "the stack [{$channel}] has a member that is neither a channel name nor a logger";
                }

                $error = $this->logChannelError($manager, $member, [...$stack, $channel]);

                if ($error !== null) {
                    return $error;
                }
            }
        }

        try {
            if ($manager instanceof LogManager) {
                $logger = (new \ReflectionMethod($manager, 'resolve'))->invoke($manager, $channel);
                (new \ReflectionMethod($manager, 'tap'))->invoke($manager, $channel, new Logger($logger, $this->laravel->make('events')));
            } elseif (is_object($manager) && method_exists($manager, 'channel')) {
                $manager->channel($channel);
            }
        } catch (Throwable $e) {
            return "[{$channel}] cannot be built (".$e::class.')';
        }

        return null;
    }

    private function pass(string $message): void
    {
        $this->line("  <fg=green>OK</>    {$message}");
    }

    private function caution(string $message): void
    {
        $this->warnings++;
        $this->line("  <fg=yellow>WARN</>  {$message}");
    }

    private function problem(string $message): void
    {
        $this->failures++;
        $this->line("  <fg=red>FAIL</>  {$message}");
    }
}
