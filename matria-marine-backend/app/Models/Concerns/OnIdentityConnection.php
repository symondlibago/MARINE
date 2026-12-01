<?php

namespace App\Models\Concerns;

use App\Support\Books;

/**
 * Read and write this model on the identity connection, whatever book is open.
 *
 * Who somebody is does not change when they switch company. Users, roles,
 * permissions and access tokens are therefore pinned to one database — v1 —
 * so there is a single login, a single password and a single set of
 * permissions serving both sets of books.
 *
 * Without this, switching the default connection would take the users table
 * with it: a person signed into v2 would be looked up in v2's empty users
 * table and thrown out mid-session, and tokens issued in one book would be
 * meaningless in the other.
 *
 * It is a trait rather than a base class because the models that need it come
 * from three places — our own User, Sanctum's token model and Spatie's role
 * and permission models — and they do not share an ancestor.
 */
trait OnIdentityConnection
{
    public function getConnectionName(): ?string
    {
        return Books::identity();
    }
}
