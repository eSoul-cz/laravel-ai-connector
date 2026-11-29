<?php

declare(strict_types=1);

namespace App\Domain\AiConnector;

use JsonException;

/**
 * The only trace of a tool's arguments in the audit log: their size and a hash (ADR-0004, Decision 11). Page text, file bytes and
 * anything else an assistant sends never reach a table or a log. The hash is of the canonical JSON (keys sorted), so the same
 * arguments give the same hash in any order.
 */
final readonly class ArgumentFingerprint
{
    private function __construct(
        public int $bytes,
        public string $hash,
    ) {}

    /** @param  array<array-key, mixed>  $arguments */
    public static function of(array $arguments): self
    {
        try {
            $json = json_encode(self::sorted($arguments), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        } catch (JsonException) {
            // Arguments that are not JSON cannot come over the protocol; hash what PHP can show of them.
            $json = serialize($arguments);
        }

        return new self(strlen($json), hash('sha256', $json));
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function sorted(array $value): array
    {
        if ( ! array_is_list($value)) {
            // SORT_STRING: the default flag compares numeric strings as numbers ('1.0' equals '1e0') and leaves their order to the input.
            ksort($value, SORT_STRING);
        }

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::sorted($item);
            }
        }

        return $value;
    }
}
