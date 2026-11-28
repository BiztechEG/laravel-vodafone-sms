<?php

namespace BiztechEG\VodafoneSms\Accounts;

use BiztechEG\VodafoneSms\Exceptions\ConfigurationException;
use Closure;

/**
 * Finds accounts by name: first in config ("vodafone-sms.accounts"), then
 * through a resolver the app registers, for accounts kept elsewhere (one per
 * tenant in a database, for example):
 *
 *     VodafoneSms::resolveAccountsUsing(fn (string $name) => Tenant::smsConfig($name));
 *
 * The resolver returns the same array shape as a config entry, or null.
 *
 * Config is read on every lookup and accounts are not cached: building one is
 * cheap, a config change (in a test, say) applies at once, and the package
 * keeps no credentials a resolver returns past the send (rotation,
 * long-running workers). A Gateway you hold on to does keep its account, so
 * ask for a new one after a change. A resolver that queries a database may
 * cache on its own side.
 */
final class AccountRepository
{
    /** @var (Closure(string): (array<string, mixed>|null))|null */
    private ?Closure $resolver = null;

    /**
     * @param  Closure(): array<string, mixed>  $config  returns the "vodafone-sms" config array
     */
    public function __construct(private readonly Closure $config) {}

    public function defaultName(): string
    {
        $default = $this->config()['default'] ?? 'main';

        return is_string($default) && $default !== '' ? $default : 'main';
    }

    public function get(?string $name = null): Account
    {
        return $this->build($name ?? $this->defaultName());
    }

    /**
     * @param  (Closure(string): (array<string, mixed>|null))|null  $resolver
     */
    public function resolveUsing(?Closure $resolver): void
    {
        $this->resolver = $resolver;
    }

    /**
     * An account that is not looked up by name: built from an array on the
     * spot, with the shared defaults filled in.
     *
     * @param  array<string, mixed>  $config
     */
    public function make(string $name, #[\SensitiveParameter] array $config): Account
    {
        $merged = array_replace_recursive($this->defaults(), $config);

        // An account's senders replace the shared ones whole. Merged key by
        // key, the lists ['D1', 'D2'] and ['Mine'] would give ['Mine', 'D2']:
        // a sender the account does not own.
        if (array_key_exists('senders', $config)) {
            $merged['senders'] = $config['senders'];
        }

        return Account::fromArray($name, $merged);
    }

    /**
     * Names of the accounts in config (a resolver's accounts can't be listed).
     *
     * @return list<string>
     */
    public function configured(): array
    {
        $accounts = $this->config()['accounts'] ?? [];

        return is_array($accounts) ? array_values(array_map('strval', array_keys($accounts))) : [];
    }

    private function build(string $name): Account
    {
        $accounts = $this->config()['accounts'] ?? [];
        $entry = is_array($accounts) ? ($accounts[$name] ?? null) : null;

        if (! is_array($entry) && $this->resolver !== null) {
            $entry = ($this->resolver)($name);
        }

        if (! is_array($entry)) {
            throw new ConfigurationException("Vodafone SMS account [{$name}] is not configured.");
        }

        return $this->make($name, $entry);
    }

    /**
     * @return array<string, mixed>
     */
    private function defaults(): array
    {
        $defaults = $this->config()['defaults'] ?? [];

        return is_array($defaults) ? $defaults : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function config(): array
    {
        return ($this->config)();
    }
}
