<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Tests\Feature;

use ESoul\LaravelAiConnector\Oauth\PendingAuthorizations;
use ESoul\LaravelAiConnector\Tests\TestCase;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;

/** The store of the requests that wait on the consent screen, apart from the HTTP flow that AuthorizeTest walks. */
final class PendingAuthorizationsTest extends TestCase
{
    public function test_a_request_is_taken_once_by_its_owner(): void {
        $pending = new PendingAuthorizations(new Repository(new ArrayStore()), 10);
        $token = $pending->put('1', self::request());

        self::assertNull($pending->take($token, '2'));
        self::assertInstanceOf(AuthorizationRequest::class, $pending->take($token, '1'));
        self::assertNull($pending->take($token, '1'));
    }

    public function test_a_request_whose_lock_is_held_by_another_decision_is_not_taken(): void {
        $store = new ArrayStore();
        $pending = new PendingAuthorizations(new Repository($store), 10);
        $token = $pending->put('1', self::request());

        $lock = $store->lock('ai-connector.authorization.' . hash('sha256', $token) . ':lock', 10);
        self::assertTrue($lock->get());

        self::assertNull($pending->take($token, '1'));

        $lock->release();
        $afterwards = new PendingAuthorizations(new Repository($store), 10);
        self::assertInstanceOf(AuthorizationRequest::class, $afterwards->take($token, '1'), 'the losing decision left the request in place');
    }

    public function test_a_store_without_locks_still_takes_a_request_once(): void {
        $pending = new PendingAuthorizations(new Repository(self::storeWithoutLocks()), 10);
        $token = $pending->put('1', self::request());

        self::assertInstanceOf(AuthorizationRequest::class, $pending->take($token, '1'));
        self::assertNull($pending->take($token, '1'));
    }

    public function test_an_expired_request_is_not_taken(): void {
        $pending = new PendingAuthorizations(new Repository(new ArrayStore()), 10);
        $token = $pending->put('1', self::request());

        $this->travel(11)->minutes();

        self::assertNull($pending->take($token, '1'));
    }

    private static function request(): AuthorizationRequest {
        $request = new AuthorizationRequest();
        $request->setState('xyz');

        return $request;
    }

    /** A cache store that offers no locks (like `apc`), delegating to an array store. */
    private static function storeWithoutLocks(): Store {
        return new class implements Store {
            private ArrayStore $inner;

            public function __construct() {
                $this->inner = new ArrayStore();
            }

            public function get($key): mixed {
                return $this->inner->get($key);
            }

            /**
             * @param  array<mixed>  $keys
             * @return array<mixed>
             */
            public function many(array $keys): array {
                return $this->inner->many($keys);
            }

            public function put($key, $value, $seconds): bool {
                return $this->inner->put($key, $value, $seconds);
            }

            /** @param  array<mixed>  $values */
            public function putMany(array $values, $seconds): bool {
                return $this->inner->putMany($values, $seconds);
            }

            public function increment($key, $value = 1): int {
                return $this->inner->increment($key, $value);
            }

            public function decrement($key, $value = 1): int {
                return $this->inner->decrement($key, $value);
            }

            public function forever($key, $value): bool {
                return $this->inner->forever($key, $value);
            }

            public function touch($key, $seconds): bool {
                return $this->inner->touch($key, $seconds);
            }

            public function forget($key): bool {
                return $this->inner->forget($key);
            }

            public function flush(): bool {
                return $this->inner->flush();
            }

            public function getPrefix(): string {
                return $this->inner->getPrefix();
            }
        };
    }
}
