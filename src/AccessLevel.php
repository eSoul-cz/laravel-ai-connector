<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector;

/**
 * What a connection may do: read only, or read and propose changes. The levels are the OAuth scopes `read` and `propose`;
 * `propose` includes `read`. A connection never has more rights than its user, which is the application's decision.
 */
enum AccessLevel: string
{
    case Read = 'read';
    case Propose = 'propose';

    /** The scope the authorization server advertises that is not a level: it only makes clients ask for a refresh token. */
    public const string OFFLINE_ACCESS = 'offline_access';

    /**
     * The highest level the scopes grant, or null when they grant none.
     *
     * @param  array<array-key, mixed>  $scopes
     */
    public static function fromScopes(array $scopes): ?self {
        if (in_array(self::Propose->value, $scopes, true)) {
            return self::Propose;
        }

        return in_array(self::Read->value, $scopes, true) ? self::Read : null;
    }

    /** @return list<non-empty-string> */
    public static function values(): array {
        return array_map(static fn (self $level): string => $level->value, self::cases());
    }

    /**
     * The scopes a token of this level carries.
     *
     * @return list<non-empty-string>
     */
    public function scopes(): array {
        return match ($this) {
            self::Read => [self::Read->value],
            self::Propose => [self::Read->value, self::Propose->value],
        };
    }

    public function atLeast(self $other): bool {
        return $this === self::Propose || $other === self::Read;
    }

    public function lower(self $other): self {
        return $this->atLeast($other) ? $other : $this;
    }
}
