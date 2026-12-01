<?php

namespace App\Models;

use App\Models\Concerns\OnIdentityConnection;
use Spatie\Permission\Models\Role as SpatieRole;

/**
 * Spatie's role model, pinned to the identity connection.
 *
 * Exists only for that pin. Permissions are the same thing in both books —
 * somebody who may see Invoices may see them whichever company's books are
 * open — so the roles table is read from v1 regardless.
 *
 * Registered in config/permission.php, which is what makes Spatie resolve this
 * class instead of its own. The pivot tables (model_has_roles,
 * role_has_permissions) follow because they are reached through the relations
 * defined here.
 */
class Role extends SpatieRole
{
    use OnIdentityConnection;
}
