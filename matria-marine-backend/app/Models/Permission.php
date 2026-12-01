<?php

namespace App\Models;

use App\Models\Concerns\OnIdentityConnection;
use Spatie\Permission\Models\Permission as SpatiePermission;

/**
 * Spatie's permission model, pinned to the identity connection.
 *
 * See App\Models\Role — same reason, same pin.
 */
class Permission extends SpatiePermission
{
    use OnIdentityConnection;
}
