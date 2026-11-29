<?php

namespace App\Models;

use App\Support\CompanyPermissions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompanyMembership extends Model
{
    protected $fillable = [
        'company_id',
        'user_id',
        'role',
        'permissions_json',
        'status',
        'created_by',
    ];

    protected function casts(): array
    {
        return ['permissions_json' => 'array'];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function hasPermission(string $permission): bool
    {
        return $this->status === 'active'
            && in_array($permission, $this->effectivePermissions(), true);
    }

    public function effectivePermissions(): array
    {
        return $this->status === 'active'
            ? array_values(array_unique(array_merge(
                CompanyPermissions::forRole($this->role),
                $this->permissions_json ?? [],
            )))
            : [];
    }
}
