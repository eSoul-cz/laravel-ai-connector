<?php

declare(strict_types=1);

namespace App\Infrastructure\AiConnector;

use App\Application\Contract\AiConnector\ConnectorPrincipalPolicy;
use App\Infrastructure\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;

/** The default policy: the principals are the `User`s of the application, and the administrators (`users.is_admin`) may connect. */
final readonly class UserPrincipalPolicy implements ConnectorPrincipalPolicy
{
    public function mayConnect(Authenticatable $principal): bool
    {
        return $this->isAdministrator($principal);
    }

    public function isAdministrator(Authenticatable $principal): bool
    {
        return $principal instanceof User && $principal->is_admin;
    }

    public function displayName(Authenticatable $principal): string
    {
        return $principal instanceof User ? $principal->name : '';
    }

    public function find(int $id): ?Authenticatable
    {
        return User::query()->find($id);
    }

    public function findByEmail(string $email): ?Authenticatable
    {
        return User::query()->where('email', $email)->first();
    }

    public function displayNames(array $ids): array
    {
        $names = [];

        foreach (User::query()->whereIn('id', $ids)->pluck('name', 'id') as $id => $name) {
            $names[(int) $id] = is_string($name) ? $name : '';
        }

        return $names;
    }

    public function displayNamesExcept(array $ids): array
    {
        $names = [];

        foreach (User::query()->whereNotIn('id', $ids)->orderBy('name')->pluck('name', 'id') as $id => $name) {
            $names[(int) $id] = is_string($name) ? $name : '';
        }

        return $names;
    }
}
