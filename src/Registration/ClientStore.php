<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Registration;

use DateTimeInterface;
use ESoul\LaravelAiConnector\AiConnector;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use LogicException;

/**
 * The package's OAuth clients in Passport's `oauth_clients` table. A row of this package has the provider `ai-connector`, no
 * secret, and the extra columns `registration`, `metadata_url` and `last_used_at`. Rows of the application's own Passport
 * clients are never read or changed here.
 */
final class ClientStore
{
    public function __construct(private readonly RedirectUriPolicy $redirects) {
    }

    public function find(string $id): ?RegisteredClient {
        if ( ! Str::isUuid($id)) {
            return null;
        }

        return $this->hydrate($this->query()->whereKey($id)->where('revoked', false)->first());
    }

    public function findByMetadataUrl(string $url): ?RegisteredClient {
        return $this->hydrate($this->query()->where('metadata_url', $url)->where('revoked', false)->first());
    }

    /**
     * @param  list<string>  $redirectUris
     * @param  list<string>  $grantTypes
     */
    public function createDynamic(string $name, array $redirectUris, array $grantTypes): RegisteredClient {
        $client = Passport::client();
        $client->forceFill([
            'id' => (string) Str::uuid(),
            'name' => $name,
            'secret' => null,
            'provider' => AiConnector::CLIENT_PROVIDER,
            'redirect_uris' => $redirectUris,
            'grant_types' => $grantTypes,
            'revoked' => false,
            'registration' => RegisteredClient::DYNAMIC,
        ])->save();

        return $this->hydrate($client) ?? throw new LogicException('The registered client cannot be read back.');
    }

    /**
     * Stores what a metadata document says about the client it names. A client that was revoked keeps its row (so that it stays
     * revoked) but is not described again and is not returned: null. Two first requests for the same URL race on the unique
     * `metadata_url`; the loser reads the row of the winner and updates it, so both get the same client.
     *
     * @param  list<string>  $redirectUris
     */
    public function upsertMetadataClient(string $url, string $name, array $redirectUris): ?RegisteredClient {
        $client = $this->query()->where('metadata_url', $url)->first();

        if ($client === null) {
            try {
                $created = $this->describe(Passport::client(), $url, $name, $redirectUris);
                $created->forceFill(['id' => (string) Str::uuid(), 'revoked' => false])->save();

                return $this->hydrate($created);
            } catch (UniqueConstraintViolationException) {
                $client = $this->query()->where('metadata_url', $url)->first() ?? throw new LogicException('The metadata client cannot be read back.');
            }
        }

        if ($client->getAttribute('revoked') === true) {
            return null;
        }

        $this->describe($client, $url, $name, $redirectUris)->save();

        return $this->hydrate($client);
    }

    /** @param  list<string>  $redirectUris */
    private function describe(Model $client, string $url, string $name, array $redirectUris): Model {
        return $client->forceFill([
            'name' => $name,
            'secret' => null,
            'provider' => AiConnector::CLIENT_PROVIDER,
            'redirect_uris' => $redirectUris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'registration' => RegisteredClient::METADATA_DOCUMENT,
            'metadata_url' => $url,
        ]);
    }

    public function touch(string $id): void {
        $this->query()->whereKey($id)->update(['last_used_at' => now()]);
    }

    /**
     * Dynamic clients, with their tokens, that have not got a token since `$before`, or never got one and were registered before
     * `$neverUsedBefore` (default: `$before`).
     */
    public function pruneDynamic(DateTimeInterface $before, ?DateTimeInterface $neverUsedBefore = null): int {
        $neverUsedBefore ??= $before;

        $ids = array_values(array_filter($this->query()
            ->toBase()
            ->where('registration', RegisteredClient::DYNAMIC)
            ->where(static function (QueryBuilder $query) use ($before, $neverUsedBefore): void {
                $query->where('last_used_at', '<', $before)
                    ->orWhere(static function (QueryBuilder $never) use ($neverUsedBefore): void {
                        $never->whereNull('last_used_at')->where('created_at', '<', $neverUsedBefore);
                    });
            })
            ->pluck('id')
            ->all(), is_string(...)));

        if ($ids === []) {
            return 0;
        }

        DB::connection($this->connection())->transaction(static function () use ($ids): void {
            $tokens = Passport::token()->newQuery()->toBase();
            $tokenIds = $tokens->whereIn('client_id', $ids)->pluck('id')->all();

            Passport::refreshToken()->newQuery()->toBase()->whereIn('access_token_id', $tokenIds)->delete();
            Passport::token()->newQuery()->toBase()->whereIn('client_id', $ids)->delete();
            Passport::authCode()->newQuery()->toBase()->whereIn('client_id', $ids)->delete();
            Passport::client()->newQuery()->toBase()->whereIn('id', $ids)->delete();
        });

        return count($ids);
    }

    /** @return Builder<Client> */
    private function query(): Builder {
        return Passport::client()->newQuery()->where('provider', AiConnector::CLIENT_PROVIDER);
    }

    private function connection(): ?string {
        return Passport::client()->getConnectionName();
    }

    /** The client of a row, or null when the row is no client or none of its redirect URIs is allowed by the policy of today. */
    private function hydrate(?Model $client): ?RegisteredClient {
        $id = $client?->getKey();

        if ( ! $client instanceof Model || ! is_string($id) || $id === '') {
            return null;
        }

        // The policy is applied on every load, not only when a URI is stored: a rule tightened later (loopback switched off, an
        // allowlist entry removed) stops what was registered under the old one.
        $redirectUris = $this->redirects->filter($this->strings($client->getAttribute('redirect_uris')));

        if ($redirectUris === []) {
            return null;
        }

        $name = $client->getAttribute('name');
        $registration = $client->getAttribute('registration');
        $metadataUrl = $client->getAttribute('metadata_url');

        return new RegisteredClient(
            id: $id,
            name: is_string($name) ? $name : '',
            redirectUris: $redirectUris,
            grantTypes: $this->strings($client->getAttribute('grant_types')),
            registration: is_string($registration) ? $registration : RegisteredClient::DYNAMIC,
            metadataUrl: is_string($metadataUrl) ? $metadataUrl : null,
        );
    }

    /** @return list<string> */
    private function strings(mixed $value): array {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }
}
