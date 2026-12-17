<?php
/**
 * ARCHION CWIMS - backwards-compatible role guard.
 *
 * The active authentication implementation is config/auth.php.
 * This file intentionally only loads that implementation; defining another
 * require_role() or db() here would create conflicting function signatures.
 */
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

/** Backwards-compatible alias for pages that previously used this name. */
if (!function_exists('current_user_can')) {
    function current_user_can(string $permissionKey): bool
    {
        return has_permission($permissionKey);
    }
}
