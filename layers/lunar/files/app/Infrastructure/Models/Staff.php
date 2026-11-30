<?php

declare(strict_types=1);

namespace App\Infrastructure\Models;

use Illuminate\Database\Eloquent\Relations\Relation;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;
use Lunar\Admin\Models\Staff as LunarStaff;

/**
 * Lunar's staff (the users of the admin panel) that an assistant can act as: Lunar's own model plus Passport's tokens, which the
 * `ai-connector` guard hands the access token to. It takes the place of Lunar's model in the auth provider `staff`
 * (AiConnectorLunarServiceProvider), so the panel signs in this class too. The customer `User` has no tokens in this variant.
 */
class Staff extends LunarStaff implements OAuthenticatable
{
    use HasApiTokens;

    /**
     * Lunar's staff is `staff` in the morph map, and its roles, permissions and activity log rows are written under that name. This class
     * is the same person in the same table, so it keeps the name (otherwise the roles given through it would be stored under its class).
     */
    public function getMorphClass(): string
    {
        $alias = Relation::getMorphAlias(LunarStaff::class);

        return is_string($alias) ? $alias : LunarStaff::class;
    }
}
