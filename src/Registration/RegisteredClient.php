<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Registration;

/** An OAuth client of the package: registered dynamically (DCR) or described by a metadata document (CIMD). Always public. */
final readonly class RegisteredClient
{
    public const string DYNAMIC = 'dcr';

    public const string METADATA_DOCUMENT = 'cimd';

    /**
     * @param  non-empty-string  $id
     * @param  list<string>  $redirectUris
     * @param  list<string>  $grantTypes
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $redirectUris,
        public array $grantTypes,
        public string $registration,
        public ?string $metadataUrl,
    ) {
    }

    /** The host the person returns to after the decision, which the consent screen shows. */
    public function redirectHost(?string $redirectUri = null): ?string {
        $host = parse_url($redirectUri ?? $this->redirectUris[0] ?? '', PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : null;
    }
}
