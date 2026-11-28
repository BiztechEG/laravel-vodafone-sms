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
 */
final class AccountRepository
{
    /** @var array<string, Account> */
    private array $resolved = [];

    /** @var (Closure(string): (array<string, mixed>|null))|null */
    private ?Closure $resolver = null;

    /**
     * @param  array<string, mixed>  $config  the "vodafone-sms" config array
     */
    public function __construct(#[\SensitiveParameter] private readonly array $config) {}

    public function defaultName(): string
    {
        $default = $this->config['default'] ?? 'main';

        return is_string($default) && $default !== '' ? $default : 'main';
    }

    public function get(?string $name = null): Account
    {
        $name ??= $this->defaultName();

        return $this->resolved[$name] ??= $this->build($name);
    }

    /**
     * @param  (Closure(string): (array<string, mixed>|null))|null  $resolver
     */
    public function resolveUsing(?Closure $resolver): void
    {
        $this->resolver = $resolver;
        $this->resolved = [];
    }

    /**
     * An account that is not looked up by name: built from an array on the
     * spot, with the shared defaults filled in.
     *
     * @param  array<string, mixed>  $config
     */
    public function make(string $name, #[\SensitiveParameter] array $config): Account
    {
        return Account::fromArray($name, array_replace_recursive($this->defaults(), $config));
    }

    /**
     * Names of the accounts in config (a resolver's accounts can't be listed).
     *
     * @return list<string>
     */
    public function configured(): array
    {
        $accounts = $this->config['accounts'] ?? [];

        return is_array($accounts) ? array_values(array_map('strval', array_keys($accounts))) : [];
    }

    public function forget(?string $name = null): void
    {
        if ($name === null) {
            $this->resolved = [];
        } else {
            unset($this->resolved[$name]);
        }
    }

    private function build(string $name): Account
    {
        $entry = $this->config['accounts'][$name] ?? null;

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
        $defaults = $this->config['defaults'] ?? [];

        return is_array($defaults) ? $defaults : [];
    }
}
