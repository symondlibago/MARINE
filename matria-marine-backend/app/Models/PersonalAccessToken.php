<?php

namespace App\Models;

use App\Models\Concerns\OnIdentityConnection;
use Laravel\Sanctum\PersonalAccessToken as SanctumToken;

/**
 * Sanctum's token model, pinned to the identity connection.
 *
 * The most important of the three pins. A Sanctum token is `{id}|{secret}`,
 * and the id is a primary key — so token 5 exists in both databases. If the
 * tokens table followed the default connection, a token issued in one book
 * would be looked up against the other book's table, where a row with that id
 * may well exist and belong to somebody else entirely.
 *
 * The secret is hashed and compared, so that lookup would fail rather than
 * admit the wrong person. But it would fail AFTER the connection had been
 * chosen, which is the wrong way round: the book is resolved FROM the token,
 * so the token has to be readable before any book is open.
 *
 * Pinning it here means there is one tokens table, read from v1, and the
 * ability it carries is what then selects the book. Registered in
 * AppServiceProvider via Sanctum::usePersonalAccessTokenModel().
 */
class PersonalAccessToken extends SanctumToken
{
    use OnIdentityConnection;
}
