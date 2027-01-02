<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Oauth;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Str;
use Laravel\Passport\Bridge\Client;
use Laravel\Passport\Bridge\Scope;
use Laravel\Passport\Bridge\User;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;

/**
 * The authorization requests that wait for a decision on the consent screen. They are kept in the cache under the random token the
 * screen posts back, not in the session: Laravel writes the whole session at the end of every request, so a concurrent request of
 * the same person (a poll of another tab, a page that was still loading after the sign-in) that read the session before the
 * consent screen stored the request would write it back without the request, and the approval would then find nothing.
 *
 * A request belongs to the person who saw the screen, lives `consent_ttl_minutes` and is taken once: only by that person, under a
 * lock where the store offers one, so two decisions on the same screen cannot both get a code.
 */
final readonly class PendingAuthorizations
{
    private const string PREFIX = 'ai-connector.authorization.';

    public function __construct(private Repository $cache, private int $ttlMinutes) {
    }

    /** Stores the request of `$user` and returns the token the consent screen posts back. */
    public function put(string $user, AuthorizationRequestInterface $request): string {
        $token = Str::random(40);

        $this->cache->put($this->key($token), [
            'user' => $user,
            'expires' => now()->addMinutes($this->ttlMinutes)->getTimestamp(),
            'request' => serialize($request),
        ], now()->addMinutes($this->ttlMinutes));

        return $token;
    }

    /** The request of `$user` that `$token` names, removed from the store; null when there is none (any more) or it is someone else's. */
    public function take(string $token, string $user): ?AuthorizationRequestInterface {
        if ($token === '') {
            return null;
        }

        $store = $this->cache->getStore();

        if ( ! $store instanceof LockProvider) {
            return $this->takeUnlocked($token, $user);
        }

        $taken = $store->lock($this->key($token) . ':lock', 10)->get(fn (): ?AuthorizationRequestInterface => $this->takeUnlocked($token, $user));

        return $taken instanceof AuthorizationRequestInterface ? $taken : null;
    }

    private function takeUnlocked(string $token, string $user): ?AuthorizationRequestInterface {
        $key = $this->key($token);
        $pending = $this->cache->get($key);

        // Someone else's token leaves the request to its owner.
        if ( ! is_array($pending) || ($pending['user'] ?? null) !== $user) {
            return null;
        }

        $this->cache->forget($key);

        if ( ! is_int($pending['expires'] ?? null) || $pending['expires'] < now()->getTimestamp() || ! is_string($pending['request'] ?? null)) {
            return null;
        }

        $request = unserialize($pending['request'], ['allowed_classes' => [AuthorizationRequest::class, Client::class, Scope::class, User::class]]);

        return $request instanceof AuthorizationRequestInterface ? $request : null;
    }

    /** The token is a secret: the key holds its hash, so a listing of the cache does not reveal it. */
    private function key(string $token): string {
        return self::PREFIX . hash('sha256', $token);
    }
}
