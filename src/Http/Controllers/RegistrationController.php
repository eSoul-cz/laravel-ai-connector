<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Http\Controllers;

use ESoul\LaravelAiConnector\Registration\ClientStore;
use ESoul\LaravelAiConnector\Registration\RedirectUriPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Dynamic client registration (RFC 7591), the fallback for clients without a metadata document. It registers public clients
 * only, whose redirect URIs all pass the allowlist (the loopback addresses of desktop clients included), and it is throttled
 * per IP address. Registering grants nothing: a person still has to approve the client on the consent screen, and a client
 * that never gets a token is pruned.
 */
final readonly class RegistrationController
{
    private const array GRANTS = ['authorization_code', 'refresh_token'];

    public function __construct(private ClientStore $clients, private RedirectUriPolicy $redirects) {
    }

    public function __invoke(Request $request): JsonResponse {
        $uris = $request->json('redirect_uris');

        $maxUris = config()->integer('ai-connector.registration.max_redirect_uris', 5);
        $maxLength = config()->integer('ai-connector.registration.max_redirect_uri_length', 255);

        if ( ! is_array($uris) || $uris === [] || count($uris) > $maxUris || array_filter($uris, is_string(...)) !== $uris) {
            return $this->error('invalid_redirect_uri', "redirect_uris must be a list of 1 to {$maxUris} URIs.");
        }

        $uris = array_values($uris);

        foreach ($uris as $uri) {
            if (strlen($uri) > $maxLength) {
                return $this->error('invalid_redirect_uri', "A redirect URI may have at most {$maxLength} characters.");
            }

            if ( ! $this->redirects->allows($uri)) {
                return $this->error('invalid_redirect_uri', 'This redirect URI is not allowed by this application.');
            }
        }

        $method = $request->json('token_endpoint_auth_method', 'none');
        $requested = $request->json('grant_types', self::GRANTS);
        $types = $request->json('response_types', ['code']);

        if ($method !== 'none') {
            return $this->error('invalid_client_metadata', 'Only public clients are registered (token_endpoint_auth_method none).');
        }

        /** @var list<string> $grants */
        $grants = is_array($requested) ? array_values(array_unique(array_filter($requested, is_string(...)))) : [];

        if ($grants === [] || count($grants) !== count((array) $requested) || array_diff($grants, self::GRANTS) !== []) {
            return $this->error('invalid_client_metadata', 'Supported grant types: authorization_code, refresh_token.');
        }

        if ($types !== ['code']) {
            return $this->error('invalid_client_metadata', 'The only response type is code.');
        }

        $name = $request->json('client_name');
        $name = is_string($name) ? trim(preg_replace('/[\x00-\x1f\x7f<>]/u', '', $name) ?? '') : '';
        $name = $name === '' ? 'MCP client' : mb_substr($name, 0, 100);

        $client = $this->clients->createDynamic($name, $uris, $grants);

        return new JsonResponse([
            'client_id' => $client->id,
            'client_id_issued_at' => time(),
            'client_name' => $client->name,
            'redirect_uris' => $client->redirectUris,
            'grant_types' => $client->grantTypes,
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ], 201, ['Cache-Control' => 'no-store']);
    }

    private function error(string $error, string $description): JsonResponse {
        return new JsonResponse(['error' => $error, 'error_description' => $description], 400, ['Cache-Control' => 'no-store']);
    }
}
