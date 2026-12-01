<?php

declare(strict_types=1);

namespace App\Filament\Admin\Traits;

/**
 * Hides Filament resources and pages whose navigation group is not in
 * brand.admin_modules, and single items listed in brand.admin_hidden_items.
 *
 * When ADMIN_MODULES is not set (null), all groups are visible (FinAegis full platform).
 * When set to a comma-separated list, only listed groups appear (e.g. Zelta mobile wallet).
 * ADMIN_HIDDEN_ITEMS lists class names (e.g. RewardQuestResource) hidden in any case.
 *
 * Usage: add `use RespectsModuleVisibility;` to any Filament Resource or Page class.
 */
trait RespectsModuleVisibility
{
    public static function shouldRegisterNavigation(): bool
    {
        /** @var array<string> $hiddenItems */
        $hiddenItems = config('brand.admin_hidden_items', []);
        if (in_array(class_basename(static::class), $hiddenItems, true)) {
            return false;
        }

        /** @var array<string>|null $allowedModules */
        $allowedModules = config('brand.admin_modules');

        // null = show all (FinAegis full platform mode)
        if ($allowedModules === null) {
            return true;
        }

        $group = static::getNavigationGroup();

        // When ADMIN_MODULES is set, ungrouped resources are hidden
        if ($group === null || $group === '') {
            return false;
        }

        return in_array($group, $allowedModules, true);
    }
}
