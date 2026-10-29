<?php

namespace App\Modules\Website\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which agencies' website requests a back-office user may see and handle.
 *
 * super-admin / admin: all agencies. Other users: the agencies they are
 * attached to (agency_user). A user attached to no agency keeps the current
 * behaviour of the rest of the back-office (no agency restriction).
 */
class WebsiteAccess
{
    public const UNRESTRICTED_ROLES = ['super-admin', 'admin'];

    /** @return string[]|null null = every agency */
    public static function agencyIds(?User $user): ?array
    {
        if (! $user || $user->hasAnyRole(self::UNRESTRICTED_ROLES)) {
            return null;
        }

        $ids = $user->agencies()->pluck('agencies.id')->all();

        return $ids === [] ? null : $ids;
    }

    public static function scope(Builder $query, ?User $user, string $column = 'agency_id'): Builder
    {
        $ids = self::agencyIds($user);

        return $ids === null ? $query : $query->whereIn($column, $ids);
    }

    public static function canAccessAgency(?User $user, ?string $agencyId): bool
    {
        $ids = self::agencyIds($user);

        return $ids === null || in_array($agencyId, $ids, true);
    }
}
