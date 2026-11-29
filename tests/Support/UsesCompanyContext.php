<?php

namespace Tests\Support;

use App\Models\User;

trait UsesCompanyContext
{
    public function actingAs($user, $guard = null)
    {
        if ($guard === 'sanctum' && $user instanceof User && $user->role !== 'developer') {
            $this->attachCompanyContext($user);
        }

        return parent::actingAs($user, $guard);
    }
}
