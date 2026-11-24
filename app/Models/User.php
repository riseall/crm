<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;
    use HasRoles {
        hasRole as spatieHasRole;
        getRoleNames as spatieGetRoleNames;
        hasPermissionTo as spatieHasPermissionTo;
        getAllPermissions as spatieGetAllPermissions;
    }

    protected $connection = 'mysql';
    protected $table = 'users';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'nik',
        'name',
        'email',
        'jabatan',
        'is_active',
        'tanggal_masuk',
        'tanggal_keluar',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'tanggal_masuk' => 'date:Y-m-d',
        'tanggal_keluar' => 'date:Y-m-d',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'remember_token',
    ];

    public function coverages()
    {
        return $this->hasMany(Mapping::class, 'cov_nik', 'nik')->active();
    }

    /**
     * Override hasRole for session-based role simulation (PHP 7.4 compatible)
     *
     * @param string|int|array|\Spatie\Permission\Contracts\Role|\Illuminate\Support\Collection $roles
     * @param string|null $guard
     * @return bool
     */
    public function hasRole($roles, string $guard = null): bool
    {
        $simulatedRole = session('simulated_role');
        if ($simulatedRole) {
            if ($roles instanceof \Illuminate\Support\Collection) {
                $roles = $roles->all();
            }

            if (is_array($roles)) {
                foreach ($roles as $role) {
                    if ($this->hasRole($role, $guard)) {
                        return true;
                    }
                }
                return false;
            }

            if (is_string($roles) && strpos($roles, '|') !== false) {
                $roleArray = explode('|', $roles);
                return in_array($simulatedRole, $roleArray, true);
            }

            if (is_object($roles) && isset($roles->name)) {
                return $roles->name === $simulatedRole;
            }

            if (is_string($roles)) {
                return $roles === $simulatedRole;
            }

            return false;
        }

        return $this->spatieHasRole($roles, $guard);
    }

    /**
     * Override hasPermissionTo for session-based role simulation (PHP 7.4 compatible)
     *
     * @param string|\Spatie\Permission\Contracts\Permission $permission
     * @param string|null $guardName
     * @return bool
     */
    public function hasPermissionTo($permission, $guardName = null): bool
    {
        $simulatedRole = session('simulated_role');
        if ($simulatedRole) {
            $role = \Spatie\Permission\Models\Role::where('name', $simulatedRole)->first();
            if ($role) {
                return $role->hasPermissionTo($permission, $guardName);
            }
            return false;
        }

        return $this->spatieHasPermissionTo($permission, $guardName);
    }

    /**
     * Override getAllPermissions for session-based role simulation (PHP 7.4 compatible)
     */
    public function getAllPermissions(): \Illuminate\Support\Collection
    {
        $simulatedRole = session('simulated_role');
        if ($simulatedRole) {
            $role = \Spatie\Permission\Models\Role::where('name', $simulatedRole)->first();
            return $role ? $role->permissions : collect();
        }

        return $this->spatieGetAllPermissions();
    }

    /**
     * Override getRoleNames for session-based role simulation (PHP 7.4 compatible)
     */
    public function getRoleNames(): \Illuminate\Support\Collection
    {
        $simulatedRole = session('simulated_role');
        if ($simulatedRole) {
            return collect([$simulatedRole]);
        }

        return $this->spatieGetRoleNames();
    }

    /**
     * Get active role name (either simulated or original).
     */
    public function getActiveRoleName(): ?string
    {
        if (session()->has('simulated_role')) {
            return session('simulated_role');
        }

        $this->loadMissing('roles');
        $firstRole = $this->roles->first();
        return $firstRole ? $firstRole->name : null;
    }

    /**
     * Check if user is currently simulating another role.
     */
    public function isSimulatingRole(): bool
    {
        return session()->has('simulated_role');
    }

    /**
     * Accessor for coverages.
     * In simulation mode, injects representative sample coverage for that role
     * so that data is filtered accurately to that role's level instead of being empty (1=0)
     * or showing national data.
     */
    public function getCoveragesAttribute()
    {
        $simulatedRole = session('simulated_role');
        if ($simulatedRole) {
            $globalRoles = ['Super Admin', 'Admin IT', 'Marketing Insight', 'Direksi', 'Demand Planner'];
            if (in_array($simulatedRole, $globalRoles, true)) {
                return collect();
            }

            if (session()->has('simulated_coverage_id')) {
                $covId = session('simulated_coverage_id');
                $m = Mapping::where('id_coverage', $covId)->where('is_active', true)->first();
                if ($m) {
                    return collect([$m]);
                }
            }

            $roleCriteria = [
                'General Manager'        => ['cov_level' => 1],
                'Regional Manager'       => ['cov_level' => 2, 'cov_level_desc' => 'RM'],
                'Product Manager'        => ['cov_level' => 2, 'cov_level_desc' => 'PM', 'id_coverage' => '3.11'],
                'Senior Area Manager'    => ['cov_level' => 3],
                'Area Manager'           => ['cov_level' => 4],
                'Medical Representative' => ['cov_level' => 5],
                'Sales Representative'   => ['cov_level' => 5],
            ];

            if (isset($roleCriteria[$simulatedRole])) {
                $criteria = $roleCriteria[$simulatedRole];
                $query = Mapping::where('is_active', true);
                if (isset($criteria['id_coverage'])) {
                    $query->where('id_coverage', $criteria['id_coverage']);
                }
                if (isset($criteria['cov_level'])) {
                    $query->where('cov_level', $criteria['cov_level']);
                }
                if (isset($criteria['cov_level_desc'])) {
                    $query->where('cov_level_desc', $criteria['cov_level_desc']);
                }
                $sampleQuery = clone $query;
                $sample = $sampleQuery->whereNotNull('cov_desc')->where('cov_desc', '!=', '')->first() ?? $query->first();
                if ($sample) {
                    return collect([$sample]);
                }
            }

            return collect();
        }

        if (! $this->relationLoaded('coverages')) {
            $this->setRelation('coverages', $this->coverages()->get());
        }

        return $this->getRelation('coverages');
    }
}
