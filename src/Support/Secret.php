<?php

namespace BiztechEG\VodafoneSms\Support;

use LogicException;
use WeakMap;

/**
 * Holds a credential without keeping it on a property.
 *
 * The value lives in a static WeakMap keyed by this object, so there is
 * nothing to see from outside: dump(), dd() and Tinker (Symfony VarDumper),
 * var_dump(), print_r(), var_export(), json_encode() and an (array) cast all
 * find an object with no state, and serialize() refuses it.
 *
 * @internal
 */
final class Secret
{
    /** @var WeakMap<self, string>|null */
    private static ?WeakMap $values = null;

    public function __construct(#[\SensitiveParameter] string $value)
    {
        self::values()[$this] = $value;
    }

    public function reveal(): string
    {
        return self::values()[$this];
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['value' => '[redacted]'];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('A Vodafone SMS credential cannot be serialized.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('A Vodafone SMS credential cannot be unserialized.');
    }

    /**
     * @param  array<string, mixed>  $state
     */
    public static function __set_state(array $state): never
    {
        throw new LogicException('A Vodafone SMS credential cannot be restored from var_export().');
    }

    private function __clone() {}

    /**
     * @return WeakMap<self, string>
     */
    private static function values(): WeakMap
    {
        return self::$values ??= new WeakMap;
    }
}
