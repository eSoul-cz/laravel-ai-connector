<?php

declare(strict_types=1);

use ESoul\LaravelAiConnector\AiConnector;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The auth provider of the user a token was issued for. A token holds only the user's id, so two providers (customers and staff,
 * each with an id 5) could not be told apart; the guard refuses a token whose provider is not its own, and one that names none. The
 * tokens of before this column were always looked up in the provider of the guard, so they get the provider configured when this
 * runs (`AiConnector::userProvider()`): a project that changes its provider afterwards leaves them with the old one, and they stop
 * working instead of finding another kind of user with the same id.
 */
return new class extends Migration {
    public function up(): void {
        if ( ! Schema::hasColumn('oauth_access_tokens', 'user_provider')) {
            Schema::table('oauth_access_tokens', static function (Blueprint $table): void {
                $table->string('user_provider', 64)->nullable();
            });
        }

        DB::connection($this->getConnection())->table('oauth_access_tokens')->whereNull('user_provider')->update(['user_provider' => AiConnector::userProvider()]);
    }

    public function down(): void {
        if (Schema::hasColumn('oauth_access_tokens', 'user_provider')) {
            Schema::table('oauth_access_tokens', static function (Blueprint $table): void {
                $table->dropColumn('user_provider');
            });
        }
    }

    public function getConnection(): ?string {
        $connection = config('passport.connection');

        return is_string($connection) ? $connection : null;
    }
};
