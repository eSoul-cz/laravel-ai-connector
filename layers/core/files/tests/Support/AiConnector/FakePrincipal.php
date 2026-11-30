<?php

declare(strict_types=1);

namespace Tests\Support\AiConnector;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * A second kind of principal in a table of its own (what the staff of a shop are next to its customers), for the tests of the
 * principal contract. `role` is `owner` (administers the connections), `clerk` (may connect, does not administer) or anything else
 * (may not connect).
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $role
 */
final class FakePrincipal extends Authenticatable implements OAuthenticatable
{
    use HasApiTokens;

    public $timestamps = false;

    protected $table = 'ai_connector_fake_principals';

    protected $guarded = [];
}
