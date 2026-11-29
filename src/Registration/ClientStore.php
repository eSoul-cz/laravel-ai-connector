<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Registration;

use DateTimeInterface;
use ESoul\LaravelAiConnector\AiConnector;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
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

    /** @param  list<string>  $redirectUris */
    public function upsertMetadataClient(string $url, string $name, array $redirectUris): RegisteredClient {
        $client = $this->query()->where('metadata_url', $url)->first() ?? Passport::client();

        $client->forceFill([
            'id' => $client->exists ? $client->getKey() : (string) Str::uuid(),
            'name' => $name,
            'secret' => null,
            'provider' => AiConnector::CLIENT_PROVIDER,
            'redirect_uris' => $redirectUris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'registration' => RegisteredClient::METADATA_DOCUMENT,
            'metadata_url' => $url,
        ]);

        if ( ! $client->exists) {
            $client->forceFill(['revoked' => false]);
        }

        $client->save();

        return $this->hydrate($client) ?? throw new LogicException('The metadata client cannot be read back.');
    }

    public function touch(string $id): void {
        $this->query()->whereKey($id)->update(['last_used_at' => now()]);
    }

    /** Dynamic clients that have not got a token since `$before` (or never, and are older than that), with their tokens. */
    public function pruneDynamic(DateTimeInterface $before): int {
        $ids = array_values(array_filter($this->query()
            ->toBase()
            ->where('registration', RegisteredClient::DYNAMIC)
            ->where(static function (QueryBuilder $query) use ($before): void {
                $query->where('last_used_at', '<', $before)
                    ->orWhere(static function (QueryBuilder $never) use ($before): void {
                        $never->whereNull('last_used_at')->where('created_at', '<', $before);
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

    private function hydrate(?Model $client): ?RegisteredClient {
        $id = $client?->getKey();

        if ( ! $client instanceof Model || ! is_string($id) || $id === '') {
            return null;
        }

        $name = $client->getAttribute('name');
        $registration = $client->getAttribute('registration');
        $metadataUrl = $client->getAttribute('metadata_url');

        return new RegisteredClient(
            id: $id,
            name: is_string($name) ? $name : '',
            redirectUris: $this->strings($client->getAttribute('redirect_uris')),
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
