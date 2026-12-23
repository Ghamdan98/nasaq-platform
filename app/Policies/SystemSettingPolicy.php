<?php

namespace App\Policies;

use App\Models\User;

class SystemSettingPolicy
{
    public function manage(User $user): bool
    {
        return $user->hasPermission('manage-system-settings');
    }
}
