<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Tests\Unit;

use ESoul\LaravelAiConnector\AccessLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccessLevelTest extends TestCase
{
    /** @return array<string, array{list<mixed>, AccessLevel|null}> */
    public static function scopeSets(): array {
        return [
            'read' => [['read'], AccessLevel::Read],
            'propose includes read' => [['propose'], AccessLevel::Propose],
            'both' => [['read', 'propose'], AccessLevel::Propose],
            'offline_access alone' => [['offline_access'], null],
            'none' => [[], null],
            'other scopes' => [['mcp:use', '*'], null],
        ];
    }

    /** @param  list<mixed>  $scopes */
    #[DataProvider('scopeSets')]
    public function test_the_level_is_the_highest_one_the_scopes_grant(array $scopes, ?AccessLevel $expected): void {
        self::assertSame($expected, AccessLevel::fromScopes($scopes));
    }

    public function test_a_level_carries_its_scopes(): void {
        self::assertSame(['read'], AccessLevel::Read->scopes());
        self::assertSame(['read', 'propose'], AccessLevel::Propose->scopes());
        self::assertSame(['read', 'propose'], AccessLevel::values());
    }

    public function test_levels_compare(): void {
        self::assertTrue(AccessLevel::Propose->atLeast(AccessLevel::Read));
        self::assertTrue(AccessLevel::Propose->atLeast(AccessLevel::Propose));
        self::assertTrue(AccessLevel::Read->atLeast(AccessLevel::Read));
        self::assertFalse(AccessLevel::Read->atLeast(AccessLevel::Propose));
        self::assertSame(AccessLevel::Read, AccessLevel::Propose->lower(AccessLevel::Read));
        self::assertSame(AccessLevel::Read, AccessLevel::Read->lower(AccessLevel::Propose));
        self::assertSame(AccessLevel::Propose, AccessLevel::Propose->lower(AccessLevel::Propose));
    }
}
