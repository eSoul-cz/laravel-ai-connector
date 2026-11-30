<?php

declare(strict_types=1);

namespace App\Domain\CQRS\Catalogue;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use App\Domain\AiConnector\ConnectorPrincipal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use LogicException;

/** Who proposed or decided: the principal by auth provider and id (like the audit log), their name as it was then, and the assistant they used. */
final readonly class ChangeAuthor
{
    public function __construct(
        public string $provider,
        public int $id,
        public string $name,
        public ?string $assistant,
    ) {}

    public static function of(Authenticatable $principal, ConnectorPrincipalPolicy $principals, ?string $assistant = null): self
    {
        $id = ConnectorPrincipal::id($principal) ?? throw new LogicException('The principal has no integer id the catalogue can record.');

        // The record names the principal by the connector's auth provider and id: an actor that is not what that provider finds for the id
        // (the panel signed in under another provider) would be recorded as somebody else, so it is refused instead.
        if ( ! ConnectorPrincipal::isOfProvider($principal, $principals->find($id))) {
            throw new AuthorizationException('The staff member is not a principal of the connector\'s auth provider (' . ConnectorPrincipal::provider() . '), so the decision cannot be recorded under it.');
        }

        $name = $principals->displayName($principal);

        return new self(ConnectorPrincipal::provider(), $id, $name === '' ? "#{$id}" : $name, $assistant === null || $assistant === '' ? null : $assistant);
    }
}
