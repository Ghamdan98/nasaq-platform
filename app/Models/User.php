<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\UserRole;
use App\Support\UserPermissions;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected $attributes = ['status' => 'active', 'role' => 'hr'];

    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'employee_id',
        'status',
        'phone',
        'permissions_json',
        'denied_permissions_json',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => 'string',
            'permissions_json' => 'array',
            'denied_permissions_json' => 'array',
        ];
    }

    public function hasRole(string|UserRole $role): bool
    {
        $expectedRole = $role instanceof UserRole ? $role->value : $role;

        return $this->role === $expectedRole;
    }

    public function companyMemberships(): HasMany
    {
        return $this->hasMany(CompanyMembership::class);
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(UserRole::ADMIN);
    }

    public function isHr(): bool
    {
        $membership = $this->companyMembership();

        return $membership ? $membership->role === 'hr' : $this->hasRole(UserRole::HR);
    }

    public function isReviewer(): bool
    {
        $membership = $this->companyMembership();

        return $membership ? $membership->role === 'reviewer' : $this->hasRole(UserRole::REVIEWER);
    }

    public function companyMembership(): ?CompanyMembership
    {
        $membership = request()->attributes->get('company_membership');

        return $membership instanceof CompanyMembership
            && (int) $membership->user_id === (int) $this->getKey()
            ? $membership
            : null;
    }

    public function canAdjustTransactionValues(): bool
    {
        $membership = $this->companyMembership();

        return ($membership instanceof CompanyMembership
                ? $membership->role !== 'reviewer'
                : $this->role !== UserRole::REVIEWER->value)
            && $this->hasPermission('adjust_transaction_values');
    }

    public function hasPermission(string $permission): bool
    {
        if ($permission === 'manage-system-settings') {
            return $this->status === 'active'
                && ($this->role === UserRole::ADMIN->value
                    || ($this->role === 'developer' && $this->hasExplicitPermission($permission)));
        }

        $membership = $this->companyMembership();
        if ($membership instanceof CompanyMembership) {
            return $membership->hasPermission($permission);
        }

        if ($this->role === 'developer') return false;
        if ($this->role === UserRole::ADMIN->value) {
            // Opt-in permissions are never implied by the admin role; they need an explicit grant.
            return ! in_array($permission, UserPermissions::OPT_IN, true)
                || $this->hasExplicitPermission($permission);
        }

        if (in_array($permission, $this->denied_permissions_json ?? [], true)) {
            return false;
        }
        $defaults = UserPermissions::defaults($this->role);

        $permissions = array_unique(array_merge($defaults, $this->permissions_json ?? []));

        return in_array($permission, $permissions, true);
    }

    public function hasExplicitPermission(string $permission): bool
    {
        return ! in_array($permission, $this->denied_permissions_json ?? [], true) && in_array($permission, $this->permissions_json ?? [], true);
    }

    public function effectivePermissions(): array
    {
        $token = $this->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            if (! $token->company_id) {
                return [];
            }

            $permissions = $this->companyMemberships()
                ->where('company_id', $token->company_id)
                ->where('status', 'active')
                ->first()
                ?->effectivePermissions() ?? [];

            if ($this->hasPermission('manage-system-settings')) {
                $permissions[] = 'manage-system-settings';
            }

            return array_values(array_unique($permissions));
        }

        if ($this->role === 'developer') return $this->hasPermission('manage-system-settings') ? ['manage-system-settings'] : [];
        $permissions = array_values(array_filter(UserPermissions::names(), fn ($permission) => $this->hasPermission($permission) && ($permission !== 'adjust_transaction_values' || ! $this->isReviewer())));

        if ($this->hasPermission('manage-system-settings')) {
            $permissions[] = 'manage-system-settings';
        }

        return $permissions;
    }
}
