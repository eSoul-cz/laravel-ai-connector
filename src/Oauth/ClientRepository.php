<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Oauth;

use ESoul\LaravelAiConnector\AiConnector;
use ESoul\LaravelAiConnector\Registration\ClientMetadataResolver;
use ESoul\LaravelAiConnector\Registration\ClientStore;
use Laravel\Passport\Bridge\Client;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;

/**
 * The clients of the authorization server: public clients only, either registered (UUID) or named by a metadata document
 * (an allowlisted https URL). A secret is never accepted: `validateClient` is only called for confidential clients, and there
 * are none.
 */
final readonly class ClientRepository implements ClientRepositoryInterface
{
    public function __construct(private ClientStore $clients, private ClientMetadataResolver $metadata) {
    }

    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface {
        $client = $this->metadata->isMetadataClientId($clientIdentifier)
            ? $this->metadata->resolve($clientIdentifier)
            : $this->clients->find($clientIdentifier);

        if ($client === null) {
            return null;
        }

        return new Client($client->id, $client->name, $client->redirectUris, false, AiConnector::CLIENT_PROVIDER, $client->grantTypes);
    }

    public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool {
        return false;
    }
}
