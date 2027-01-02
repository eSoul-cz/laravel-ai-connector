<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Registration;

/**
 * The redirect URIs a client may use: the allowlist of the configuration and, for desktop clients, the loopback addresses.
 * Every URI of a client, registered or taken from a metadata document, passes through here; nothing is allowed by default
 * that the configuration does not name.
 */
final readonly class RedirectUriPolicy
{
    private const int MAX_LENGTH = 2048;

    private const array LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    /** @param  list<string>  $allowed */
    public function __construct(private array $allowed, private bool $allowLoopback) {
    }

    public static function fromConfig(): self {
        $allowed = array_values(array_filter(
            config()->array('ai-connector.redirect_uris.allowed', []),
            static fn (mixed $entry): bool => is_string($entry) && $entry !== '' && $entry !== '*',
        ));

        return new self($allowed, config()->boolean('ai-connector.redirect_uris.allow_loopback', true));
    }

    public function allows(string $uri): bool {
        if ($uri === '' || strlen($uri) > self::MAX_LENGTH || preg_match('/[\x00-\x20\x7f]/', $uri) === 1) {
            return false;
        }

        $parts = parse_url($uri);

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return false;
        }

        if ($parts['scheme'] === 'http') {
            return $this->allowLoopback && in_array(strtolower($parts['host']), self::LOOPBACK_HOSTS, true) && $this->hasPlainPath($uri);
        }

        if ($parts['scheme'] !== 'https') {
            return false;
        }

        foreach ($this->allowed as $entry) {
            if (str_ends_with($entry, '*') ? $this->matchesPrefix($uri, substr($entry, 0, -1)) : $uri === $entry) {
                return true;
            }
        }

        return false;
    }

    /**
     * An entry with `*` covers the URIs that continue its prefix with plain path characters only: no query, no percent-encoding
     * (an encoded dot or slash), no backslash and no dot segment, so the path means the same before and after a server or a
     * browser normalises it.
     */
    private function matchesPrefix(string $uri, string $prefix): bool {
        if ( ! str_starts_with($uri, $prefix)) {
            return false;
        }

        return preg_match('~^[A-Za-z0-9._\~/-]*$~D', substr($uri, strlen($prefix))) === 1 && $this->hasPlainPath($uri);
    }

    /** No backslash, no encoded slash and no dot segment in the path, however many times they are percent-encoded. */
    private function hasPlainPath(string $uri): bool {
        $path = explode('?', $uri, 2)[0];
        $decoded = $path;

        do {
            $previous = $decoded;
            $decoded = rawurldecode($previous);
        } while ($decoded !== $previous);

        return ! str_contains($decoded, '\\')
            && substr_count($decoded, '/') === substr_count($path, '/')
            && preg_match('~/\.{1,2}(/|$)~D', $decoded) === 0;
    }

    /**
     * @param  list<mixed>  $uris
     * @return list<string> the allowed ones, in order, without repeats
     */
    public function filter(array $uris): array {
        $kept = [];

        foreach ($uris as $uri) {
            if (is_string($uri) && $this->allows($uri) && ! in_array($uri, $kept, true)) {
                $kept[] = $uri;
            }
        }

        return $kept;
    }
}
