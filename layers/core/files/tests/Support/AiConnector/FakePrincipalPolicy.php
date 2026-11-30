<?php

declare(strict_types=1);

namespace Tests\Support\AiConnector;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use Illuminate\Contracts\Auth\Authenticatable;

/** A policy for FakePrincipal: owners and clerks may connect, only owners administer. A `User` is no principal of it. */
final readonly class FakePrincipalPolicy implements ConnectorPrincipalPolicy
{
    public function mayConnect(Authenticatable $principal): bool
    {
        return $principal instanceof FakePrincipal && in_array($principal->role, ['owner', 'clerk'], true);
    }

    public function isAdministrator(Authenticatable $principal): bool
    {
        return $principal instanceof FakePrincipal && $principal->role === 'owner';
    }

    public function displayName(Authenticatable $principal): string
    {
        return $principal instanceof FakePrincipal ? $principal->name : '';
    }

    public function find(int $id): ?Authenticatable
    {
        return FakePrincipal::query()->find($id);
    }

    public function findByEmail(string $email): ?Authenticatable
    {
        return FakePrincipal::query()->where('email', $email)->first();
    }

    public function displayNames(array $ids): array
    {
        $names = [];

        foreach (FakePrincipal::query()->whereIn('id', $ids)->pluck('name', 'id') as $id => $name) {
            $names[(int) $id] = is_string($name) ? $name : '';
        }

        return $names;
    }

    public function displayNamesExcept(array $ids): array
    {
        $names = [];

        foreach (FakePrincipal::query()->whereNotIn('id', $ids)->orderBy('name')->pluck('name', 'id') as $id => $name) {
            $names[(int) $id] = is_string($name) ? $name : '';
        }

        return $names;
    }
}
