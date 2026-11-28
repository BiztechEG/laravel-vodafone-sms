<?php

namespace BiztechEG\VodafoneSms\Support;

use Psr\Log\LoggerInterface;

/**
 * The package's logger for real sends. It keeps an allow-list of metadata keys
 * as short scalars and drops everything else, so numbers, texts, passwords
 * and hashes can never reach a log.
 *
 * No channel configured (vodafone-sms.log_channel) = no logging.
 *
 * It never throws: it logs after Vodafone has answered, and a broken log
 * channel must not turn a delivered SMS into an exception (a caller would
 * retry and send it twice) or lose the rest of a campaign.
 *
 * @internal
 */
final class SafeLog
{
    public const KEYS = [
        'account', 'endpoint', 'count', 'submitted', 'chunk', 'chunks', 'status', 'code', 'http_status', 'reference',
        'duplicates', 'error',
    ];

    private const MAX_LENGTH = 80;

    public function __construct(private readonly ?LoggerInterface $logger) {}

    /**
     * @param  array<string, mixed>  $context
     */
    public function info(string $event, array $context = []): void
    {
        try {
            $this->logger?->info('vodafone-sms.'.$event, $this->filter($context));
        } catch (\Throwable) {
            // See the class docblock.
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function warning(string $event, array $context = []): void
    {
        try {
            $this->logger?->warning('vodafone-sms.'.$event, $this->filter($context));
        } catch (\Throwable) {
            // See the class docblock.
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, int|string|bool|null>
     */
    public function filter(array $context): array
    {
        $safe = [];

        foreach ($context as $key => $value) {
            if (! in_array($key, self::KEYS, true)) {
                continue;
            }

            if ($value instanceof \BackedEnum) {
                $value = $value->value;
            }

            if (is_int($value) || is_bool($value) || $value === null) {
                $safe[$key] = $value;
            } elseif (is_string($value)) {
                $safe[$key] = mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value) ?? '', 0, self::MAX_LENGTH);
            }
        }

        return $safe;
    }
}
