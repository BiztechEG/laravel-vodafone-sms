<?php

namespace BiztechEG\VodafoneSms\Console;

use BackedEnum;
use BiztechEG\VodafoneSms\Accounts\Account;
use BiztechEG\VodafoneSms\Accounts\AccountRepository;
use BiztechEG\VodafoneSms\VodafoneSms;
use Illuminate\Console\Command;
use Illuminate\Log\LogManager;
use Psr\Log\LoggerInterface;
use Throwable;
use UnitEnum;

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
     * that throws, so a broken log_channel would otherwise go unnoticed.
     *
     * The config is checked first without building anything (every name
     * known, no stack containing itself, each member taken as Laravel takes
     * it: a logger as it is, a name as LogManager::parseDriver() reads it
     * (trimmed from Laravel 11.33, as it is before), an enum as its value from
     * Laravel 13.3, which reads one with enum_value()). The channel is then built once,
     * through LogManager::channel() as a send builds it, so each tap runs once
     * as it does at runtime. LogManager keeps only a channel it built without
     * the fallback, so every channel that build needed, stack members
     * included, must be among its channels afterwards. A failure leaves
     * Laravel's own "Unable to create configured logger" entry, with the
     * exception, in its emergency log. A channel already built, with
     * Log::build() say, is fine, but a stack already built is forgotten and
     * built again: one built while a member was failing keeps the emergency
     * logger in it, even once that member builds. Its members already built
     * are reused, so their taps do not run again.
     */
    private function checkLogChannel(mixed $channel): void
    {
        if (! is_string($channel) || $channel === '') {
            $this->pass('log channel: none (sends are not logged)');

            return;
        }

        $manager = $this->laravel->make('log');
        $needed = $stale = [];
        $error = $this->logChannelConfigError($manager, $channel, [], $needed, $stale)
            ?? $this->logChannelBuildError($manager, $channel, $needed, $stale);

        $error === null
            ? $this->pass("log channel: {$channel}")
            : $this->problem("log_channel [{$channel}]: {$error}; nothing would be logged");
    }

    /**
     * @param  list<string>  $stack  the stacks being checked, to catch one that contains itself
     * @param  list<string>  $needed  the channels the build has to make, filled in here
     * @param  list<string>  $stale  the stacks already built, to build again, filled in here
     */
    private function logChannelConfigError(mixed $manager, string $channel, array $stack, array &$needed, array &$stale): ?string
    {
        $channel = $this->channelName($manager, $channel);
        $built = $manager instanceof LogManager && array_key_exists($channel, $manager->getChannels());
        $config = config("logging.channels.{$channel}");

        if (! is_array($config)) {
            if ($built) {
                return null;
            }

            return trim($channel) !== $channel && is_array(config('logging.channels.'.trim($channel)))
                ? "[{$channel}] is not in logging.channels (this Laravel version does not trim the spaces around a channel name)"
                : "[{$channel}] is not in logging.channels";
        }

        if (in_array($channel, $stack, true)) {
            return "the stack [{$channel}] contains itself";
        }

        if (($config['driver'] ?? null) !== 'stack') {
            if (! $built) {
                $needed[] = $channel;
            }

            return null;
        }

        $needed[] = $channel;

        if ($built) {
            $stale[] = $channel;
        }

        $members = $config['channels'] ?? [];
        $members = is_string($members) ? explode(',', $members) : (is_array($members) ? $members : []);

        foreach ($members as $member) {
            if ($member instanceof LoggerInterface) {
                continue;
            }

            if ($member instanceof UnitEnum) {
                if (! self::readsEnumChannelNames($this->laravel->version())) {
                    return "the stack [{$channel}] has an enum member: Laravel takes an enum as a channel name from 13.3 on";
                }

                $member = $member instanceof BackedEnum ? (string) $member->value : $member->name;
            }

            if (! is_string($member)) {
                return "the stack [{$channel}] has a member that is neither a channel name nor a logger";
            }

            $error = $this->logChannelConfigError($manager, $member, [...$stack, $channel], $needed, $stale);

            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    /**
     * Whether this Laravel version's LogManager::driver() reads an enum as a
     * channel name (with enum_value(), from 13.3.0). Only the major and minor
     * numbers count, so a pre-release or a dev branch ('13.x-dev') is taken
     * as the release it leads to.
     *
     * @internal
     */
    public static function readsEnumChannelNames(string $version): bool
    {
        if (preg_match('/^v?(\d+)\.(\d+|x)/i', $version, $match) !== 1) {
            return false;
        }

        $major = (int) $match[1];

        return $major > 13 || ($major === 13 && (strtolower($match[2]) === 'x' || (int) $match[2] >= 3));
    }

    /**
     * A channel name as the installed LogManager reads it: parseDriver() has
     * trimmed it since Laravel 11.33 and leaves it as it is before. It reads
     * only the config, so calling it changes nothing.
     */
    private function channelName(mixed $manager, string $name): string
    {
        if (! $manager instanceof LogManager) {
            return $name;
        }

        try {
            $parsed = (new \ReflectionMethod($manager, 'parseDriver'))->invoke($manager, $name);
        } catch (Throwable) {
            return $name;
        }

        return is_string($parsed) ? $parsed : $name;
    }

    /**
     * @param  list<string>  $needed
     * @param  list<string>  $stale
     */
    private function logChannelBuildError(mixed $manager, string $channel, array $needed, array $stale): ?string
    {
        try {
            if ($manager instanceof LogManager) {
                foreach ($stale as $name) {
                    $manager->forgetChannel($name);
                }
            }

            if (is_object($manager) && method_exists($manager, 'channel')) {
                $manager->channel($channel);
            }
        } catch (Throwable $e) {
            return "[{$channel}] cannot be built (".$e::class.')';
        }

        if (! $manager instanceof LogManager) {
            return null;
        }

        $built = $manager->getChannels();

        foreach ($needed as $name) {
            if (! array_key_exists($name, $built)) {
                return "[{$name}] cannot be built: Laravel used its emergency logger instead (its log says why)";
            }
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
