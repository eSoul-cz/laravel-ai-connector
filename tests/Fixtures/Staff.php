<?php

declare(strict_types=1);

namespace ESoul\LaravelAiConnector\Tests\Fixtures;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * A second kind of principal in its own table, with ids that collide with the ids of `User` (the staff of a shop next to its customers).
 *
 * @property int $id
 * @property string $name
 */
final class Staff extends Authenticatable implements OAuthenticatable
{
    use HasApiTokens;

    protected $table = 'staff';

    protected $guarded = [];

    protected $hidden = ['password'];
}
