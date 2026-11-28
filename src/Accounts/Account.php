<?php

namespace BiztechEG\VodafoneSms\Accounts;

use BiztechEG\VodafoneSms\Exceptions\ConfigurationException;
use BiztechEG\VodafoneSms\Exceptions\SenderNotAllowedException;
use BiztechEG\VodafoneSms\Support\Secret;

/**
 * One E'len account: its credentials, sender names and settings.
 *
 * Secrets are checked when a request is signed, never when the object is
 * built. They are held in Secret objects, so dump(), dd(), Tinker,
 * var_dump(), print_r(), var_export() and json_encode() never show them,
 * and serialize() refuses the account.
 */
final class Account
{
    public const KEY_MODES = ['raw', 'hex'];

    private readonly ?Secret $accountId;

    private readonly ?Secret $password;

    private readonly ?Secret $secret;

    /**
     * @param  array<string, string>  $senders  alias => sender name (fromArray() turns a plain list into name => name).
     *                                          An alias spelled like another entry's sender name is refused.
     */
    public function __construct(
        public readonly string $name,
        #[\SensitiveParameter] ?string $accountId,
        #[\SensitiveParameter] ?string $password,
        #[\SensitiveParameter] ?string $secret,
        public readonly array $senders = [],
        public readonly ?string $defaultSender = null,
        public readonly string $keyMode = 'raw',
        public readonly string $baseUrl = 'https://e3len.vodafone.com.eg/web2sms/sms/submit',
        public readonly bool $allowInternational = false,
        public readonly ?int $maxSegments = 6,
        public readonly int $timeout = 15,
        public readonly int $connectTimeout = 5,
    ) {
        $this->accountId = $accountId === null ? null : new Secret($accountId);
        $this->password = $password === null ? null : new Secret($password);
        $this->secret = $secret === null ? null : new Secret($secret);

        if (! in_array($keyMode, self::KEY_MODES, true)) {
            throw new ConfigurationException("Vodafone SMS account [{$name}]: key_mode must be raw or hex, [{$keyMode}] given.");
        }

        if (! str_starts_with(strtolower($baseUrl), 'https://')) {
            throw new ConfigurationException("Vodafone SMS account [{$name}]: base_url must use https.");
        }

        self::assertUnambiguous($name, $senders);
    }

    /**
     * @param  array<string, mixed>  $config  the account entry merged over the shared defaults
     */
    public static function fromArray(string $name, #[\SensitiveParameter] array $config): self
    {
        $http = is_array($config['http'] ?? null) ? $config['http'] : [];
        // An explicit null means no limit, so ?? (which treats null as missing) cannot be used.
        $maxSegments = array_key_exists('max_segments', $config) ? $config['max_segments'] : 6;

        return new self(
            name: $name,
            accountId: self::string($config['account_id'] ?? null),
            password: self::credential($config['password'] ?? null),
            secret: self::credential($config['secret'] ?? null),
            senders: self::senders($name, $config['senders'] ?? []),
            defaultSender: self::string($config['default_sender'] ?? null),
            keyMode: strtolower(self::string($config['key_mode'] ?? null) ?? 'raw'),
            baseUrl: self::string($config['base_url'] ?? null) ?? 'https://e3len.vodafone.com.eg/web2sms/sms/submit',
            // filter_var, not (bool): a resolver reading a database may hand over "false" or "0".
            allowInternational: filter_var($config['allow_international'] ?? false, FILTER_VALIDATE_BOOLEAN),
            maxSegments: $maxSegments === null ? null : max(1, (int) $maxSegments),
            timeout: max(1, (int) ($http['timeout'] ?? 15)),
            connectTimeout: max(1, (int) ($http['connect_timeout'] ?? 5)),
        );
    }

    public function accountId(): string
    {
        return $this->require($this->accountId, 'account_id');
    }

    public function password(): string
    {
        return $this->require($this->password, 'password');
    }

    public function secret(): string
    {
        return $this->require($this->secret, 'secret');
    }

    public function hasCredentials(): bool
    {
        return $this->accountId !== null && $this->password !== null && $this->secret !== null;
    }

    /**
     * The HMAC key, built from the secret as key_mode says.
     */
    public function hmacKey(): string
    {
        $secret = $this->secret();

        if ($this->keyMode === 'raw') {
            return $secret;
        }

        if (strlen($secret) % 2 !== 0 || ! ctype_xdigit($secret)) {
            throw new ConfigurationException("Vodafone SMS account [{$this->name}]: key_mode is hex but the secret is not a hex string.");
        }

        return (string) hex2bin($secret);
    }

    /**
     * Turns an alias, a sender name or null (the default) into the sender
     * name Vodafone expects, refusing names the account does not have.
     */
    public function resolveSender(?string $sender = null): string
    {
        $sender = $sender === null ? null : trim($sender);

        if ($sender === null || $sender === '') {
            return $this->defaultSenderName();
        }

        if (isset($this->senders[$sender])) {
            return $this->senders[$sender];
        }

        if ($this->senders === [] || in_array($sender, $this->senders, true)) {
            return $sender;
        }

        throw new SenderNotAllowedException(sprintf(
            'Sender [%s] is not configured for Vodafone SMS account [%s]. Configured: %s.',
            $sender,
            $this->name,
            implode(', ', array_unique(array_values($this->senders))),
        ));
    }

    public function defaultSenderName(): string
    {
        if ($this->defaultSender !== null) {
            return $this->resolveSender($this->defaultSender);
        }

        $names = array_values(array_unique($this->senders));

        if (count($names) === 1) {
            return $names[0];
        }

        throw new ConfigurationException(
            "Vodafone SMS account [{$this->name}] has no default sender: set default_sender, or pass a sender."
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'name' => $this->name,
            'accountId' => $this->accountId === null ? null : '[redacted]',
            'password' => $this->password === null ? null : '[redacted]',
            'secret' => $this->secret === null ? null : '[redacted]',
            'senders' => $this->senders,
            'defaultSender' => $this->defaultSender,
            'keyMode' => $this->keyMode,
            'baseUrl' => $this->baseUrl,
            'allowInternational' => $this->allowInternational,
            'maxSegments' => $this->maxSegments,
            'timeout' => $this->timeout,
            'connectTimeout' => $this->connectTimeout,
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function senders(string $account, mixed $senders): array
    {
        if (is_string($senders)) {
            $senders = explode(',', $senders);
        }

        if (! is_array($senders)) {
            throw new ConfigurationException("Vodafone SMS account [{$account}]: senders must be a list or an alias => name map.");
        }

        // A list names its senders; anything else maps aliases to names. PHP
        // turns a numeric alias such as '2020' into an int key, so the key
        // type alone cannot tell the two apart.
        $isList = array_is_list($senders);
        $map = [];

        foreach ($senders as $alias => $name) {
            $name = is_scalar($name) ? trim((string) $name) : '';

            if ($name === '') {
                continue;
            }

            $map[$isList ? $name : trim((string) $alias)] = $name;
        }

        return $map;
    }

    /**
     * An alias spelled like another entry's sender name is ambiguous: "b"
     * could mean the sender b or the alias b. Refuse the map rather than
     * guess, so a message never goes out under the wrong name. Checked in
     * the constructor, so an Account built directly cannot skip it.
     *
     * @param  array<array-key, string>  $senders
     */
    private static function assertUnambiguous(string $account, array $senders): void
    {
        foreach ($senders as $alias => $name) {
            $alias = (string) $alias;

            if ($alias !== $name && in_array($alias, $senders, true)) {
                throw new ConfigurationException(sprintf(
                    'Vodafone SMS account [%s]: the alias [%s] is also a sender name in the list; rename the alias.',
                    $account,
                    $alias,
                ));
            }
        }
    }

    /**
     * A password or secret is kept exactly as given: trimming would sign
     * with a different key than the one Vodafone holds. Only a blank value
     * counts as missing.
     */
    private static function credential(mixed $value): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private static function string(mixed $value): ?string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private function require(?Secret $value, string $key): string
    {
        if ($value === null) {
            throw new ConfigurationException("Vodafone SMS account [{$this->name}]: {$key} is not set.");
        }

        return $value->reveal();
    }
}
