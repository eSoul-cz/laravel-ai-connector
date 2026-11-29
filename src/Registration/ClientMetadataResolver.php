<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Registration;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * Client ID Metadata Documents: a `client_id` that is an https URL names a JSON document the client publishes about itself
 * (name, redirect URIs). The identity of the client is that URL, which a registration cannot fake. The fetch is the one
 * outbound request of the package and is limited on every side: allowlisted hosts only (exact match, no credentials, default
 * port), https only, no redirect to anywhere but the same host, a timeout, a size limit, a cache. Anything wrong with the URL or
 * the document means "no such client".
 */
final readonly class ClientMetadataResolver
{
    private const int MAX_URL_LENGTH = 255;

    private const int MAX_REDIRECTS = 2;

    /**
     * @param  list<string>  $allowedHosts
     */
    public function __construct(
        private Cache $cache,
        private ClientStore $clients,
        private RedirectUriPolicy $redirects,
        private array $allowedHosts,
        private int $maxBytes,
        private int $timeoutSeconds,
        private int $cacheTtlSeconds,
    ) {
    }

    public function isMetadataClientId(string $clientId): bool {
        return str_starts_with(strtolower($clientId), 'https://');
    }

    /** The client the URL describes, stored for the tokens that will refer to it; null when it cannot be trusted. */
    public function resolve(string $clientId): ?RegisteredClient {
        if ( ! $this->isAllowedUrl($clientId)) {
            return null;
        }

        try {
            $document = $this->document($clientId);
        } catch (MetadataUnavailable) {
            // An outage, not a verdict: a client that was valid before stays valid for its stored data (the redirect URIs it is
            // loaded with are checked against the policy again). A document that was refused is never replaced by stored data.
            return $this->clients->findByMetadataUrl($clientId);
        }

        if ($document === null) {
            return null;
        }

        return $this->clients->upsertMetadataClient($clientId, $document['name'], $document['redirect_uris']);
    }

    public function isAllowedUrl(string $url): bool {
        if (strlen($url) > self::MAX_URL_LENGTH || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            return false;
        }

        $parts = parse_url($url);

        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host'])) {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || (isset($parts['port']) && $parts['port'] !== 443)) {
            return false;
        }

        $path = $parts['path'] ?? '';

        if ($path === '' || $path === '/' || preg_match('#(^|/)\.\.?(/|$)#', $path) === 1) {
            return false;
        }

        return in_array(strtolower($parts['host']), $this->allowedHosts, true);
    }

    /**
     * @return array{name: string, redirect_uris: non-empty-list<string>}|null null when the document is refused
     *
     * @throws MetadataUnavailable when it cannot be fetched at all
     */
    private function document(string $url): ?array {
        $key = 'ai-connector:client-metadata:' . sha1($url);
        $cached = $this->cache->get($key);

        if (is_array($cached) && is_string($cached['name'] ?? null) && is_array($cached['redirect_uris'] ?? null)) {
            // The policy of today applies to a cached document as well as to a fetched one.
            $uris = $this->redirects->filter(array_values($cached['redirect_uris']));

            return $uris === [] ? null : ['name' => $cached['name'], 'redirect_uris' => $uris];
        }

        try {
            $document = $this->validate($url, $this->fetch($url));
        } catch (MetadataUnavailable $exception) {
            Log::warning('AI connector: the client metadata document of ' . $url . ' cannot be fetched: ' . $exception->getMessage());

            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('AI connector: the client metadata document of ' . $url . ' was refused: ' . $exception->getMessage());

            return null;
        }

        $this->cache->put($key, $document, $this->cacheTtlSeconds);

        return $document;
    }

    /** @throws RuntimeException|MetadataUnavailable */
    private function fetch(string $url): string {
        $current = $url;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            try {
                $response = $this->request($current);
            } catch (ConnectionException $exception) {
                throw new MetadataUnavailable('The host cannot be reached: ' . $exception->getMessage(), previous: $exception);
            }

            if ($response->status() >= 300 && $response->status() < 400) {
                $next = $response->header('Location');

                if ($next === '' || ! $this->sameHost($url, $next)) {
                    throw new RuntimeException('The document redirects away from its host.');
                }

                $current = $next;

                continue;
            }

            if ($response->serverError()) {
                throw new MetadataUnavailable('The host answered HTTP ' . $response->status() . '.');
            }

            if ( ! $response->successful()) {
                throw new RuntimeException('The document answered HTTP ' . $response->status() . '.');
            }

            $length = $response->header('Content-Length');

            if ($length !== '' && (int) $length > $this->maxBytes) {
                throw new RuntimeException('The document is larger than ' . $this->maxBytes . ' bytes.');
            }

            $body = $response->body();

            if (strlen($body) > $this->maxBytes) {
                throw new RuntimeException('The document is larger than ' . $this->maxBytes . ' bytes.');
            }

            return $body;
        }

        throw new RuntimeException('The document redirects too often.');
    }

    private function request(string $url): Response {
        $limit = $this->maxBytes;

        return Http::timeout($this->timeoutSeconds)
            ->connectTimeout($this->timeoutSeconds)
            ->accept('application/json')
            ->withOptions([
                'allow_redirects' => false,
                'on_headers' => static function (ResponseInterface $response) use ($limit): void {
                    $length = $response->getHeaderLine('Content-Length');

                    if ($length !== '' && (int) $length > $limit) {
                        throw new RuntimeException('The document is larger than ' . $limit . ' bytes.');
                    }
                },
                'progress' => static function (int|float $downloadTotal, int|float $downloaded) use ($limit): void {
                    if ($downloaded > $limit) {
                        throw new RuntimeException('The document is larger than ' . $limit . ' bytes.');
                    }
                },
            ])
            ->get($url);
    }

    private function sameHost(string $url, string $location): bool {
        if ( ! $this->isAllowedUrl($location)) {
            return false;
        }

        return strcasecmp((string) parse_url($url, PHP_URL_HOST), (string) parse_url($location, PHP_URL_HOST)) === 0;
    }

    /**
     * @return array{name: string, redirect_uris: non-empty-list<string>}
     *
     * @throws JsonException|RuntimeException
     */
    private function validate(string $url, string $body): array {
        $document = json_decode($body, true, 16, JSON_THROW_ON_ERROR);

        if ( ! is_array($document) || ($document['client_id'] ?? null) !== $url) {
            throw new RuntimeException('The client_id of the document is not its URL.');
        }

        $method = $document['token_endpoint_auth_method'] ?? 'none';

        if ($method !== 'none' || isset($document['client_secret']) || isset($document['jwks']) || isset($document['jwks_uri'])) {
            throw new RuntimeException('Only public clients are accepted.');
        }

        $uris = $this->redirects->filter(is_array($document['redirect_uris'] ?? null) ? array_values($document['redirect_uris']) : []);

        if ($uris === []) {
            throw new RuntimeException('The document has no redirect URI this application allows.');
        }

        $name = $document['client_name'] ?? null;
        $name = is_string($name) ? trim(preg_replace('/[\x00-\x1f\x7f<>]/u', '', $name) ?? '') : '';

        return [
            'name' => $name === '' ? (string) parse_url($url, PHP_URL_HOST) : mb_substr($name, 0, 100),
            'redirect_uris' => $uris,
        ];
    }
}
