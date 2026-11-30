<?php

declare(strict_types=1);

namespace Tests\Support\AiConnector;

use App\Infrastructure\Models\Staff;
use App\Infrastructure\Models\User;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Database\Factories\StaffFactory;

/**
 * What the tests of the AI connector of laravel-lunar need on top of InteractsWithConnector: Lunar staff (the principals) and customers
 * (who never are), and the walk through the OAuth endpoints as a person at the authorize step.
 */
trait InteractsWithLunarStaff
{
    use InteractsWithConnector;

    protected const string REDIRECT_URI = 'https://claude.ai/api/mcp/auth_callback';

    protected const string VERIFIER = 'a-verifier-that-is-long-enough-for-pkce-0123456789-abcdef';

    /** A member of Lunar's staff, as the model the auth provider `staff` and the connector's guard find. */
    protected function staff(bool $admin = true, string $firstName = 'Jana', string $lastName = 'Nováková', ?int $id = null): Staff
    {
        $created = StaffFactory::new()->create(['admin' => $admin, 'first_name' => $firstName, 'last_name' => $lastName, ...($id === null ? [] : ['id' => $id])]);

        return Staff::query()->findOrFail($created->getKey());
    }

    /** A customer of the shop (`users`), with the id of a staff member when given one. */
    protected function customer(string $name = 'Zákazník', ?int $id = null): User
    {
        return User::factory()->create(['name' => $name, ...($id === null ? [] : ['id' => $id])]);
    }

    protected function registerClient(): string
    {
        return (string) $this->postJson('/oauth/register', ['client_name' => 'Claude', 'redirect_uris' => [self::REDIRECT_URI]])->assertCreated()->json('client_id');
    }

    protected function authorizeUrl(string $clientId, string $scope = 'read propose'): string
    {
        return '/oauth/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT_URI,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', self::VERIFIER, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => 'xyz',
            'scope' => $scope,
            'resource' => url('/mcp'),
        ]);
    }

    /** Marks every access token as issued for the auth provider of customers, which is what a token of a customer would say. */
    protected function issuedForCustomers(): void
    {
        DB::table('oauth_access_tokens')->update(['user_provider' => 'users']);
    }
}
