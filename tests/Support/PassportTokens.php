<?php

namespace Tests\Support;

use ClarionApp\Backend\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Passport\AccessToken;

/**
 * Passport access tokens for the fast suite, stored the way a node stores
 * them.
 *
 * `oauth_access_tokens` is declared by hand, column for column as
 * clarion-app/backend's PassportMigrations create it on a node. A token
 * built by fromStoredRow() carries only the attributes Passport's guard
 * puts on it (`oauth_access_token_id`, `oauth_client_id`, `oauth_user_id`,
 * `oauth_scopes`), so reading its `name` really reads the stored row, as
 * on a node.
 */
final class PassportTokens
{
    public const TABLE = 'oauth_access_tokens';

    public static function declareTable(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->string('id', 100)->primary();
            $table->uuid('user_id')->nullable()->index();
            $table->uuid('client_id');
            $table->string('name')->nullable();
            $table->text('scopes')->nullable();
            $table->boolean('revoked');
            $table->timestamps();
            $table->dateTime('expires_at')->nullable();
        });
    }

    /**
     * Store a token named $name for $user and return it as Passport's guard
     * attaches it: from its id only, so `name` is read from the row.
     */
    public static function fromStoredRow(User $user, ?string $name): AccessToken
    {
        return new AccessToken(self::store($user, $name));
    }

    /**
     * Store a token named $name for $user and return it with `name` already
     * among its attributes (no row is read for it).
     */
    public static function withNameAttribute(User $user, ?string $name): AccessToken
    {
        return new AccessToken(self::store($user, $name) + ['name' => $name]);
    }

    /** @return array<string, mixed> the attributes Passport's guard puts on an access token */
    private static function store(User $user, ?string $name): array
    {
        $id = bin2hex(random_bytes(40));
        $clientId = (string) Str::uuid();
        $now = Carbon::now();

        DB::table(self::TABLE)->insert([
            'id'         => $id,
            'user_id'    => (string) $user->id,
            'client_id'  => $clientId,
            'name'       => $name,
            'scopes'     => '[]',
            'revoked'    => false,
            'created_at' => $now,
            'updated_at' => $now,
            'expires_at' => $now->copy()->addYear(),
        ]);

        return [
            'oauth_access_token_id' => $id,
            'oauth_client_id'       => $clientId,
            'oauth_user_id'         => (string) $user->id,
            'oauth_scopes'          => [],
        ];
    }
}
