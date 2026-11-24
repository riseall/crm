<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionController extends Controller
{
    public function __construct()
    {
        $this->middleware(['auth', 'permission:manage-data-master']);
    }

    /**
     * Tampilkan halaman User Access Matrix / Role & Permission Management.
     */
    public function index()
    {
        $orderedRoleNames = config('roles_mapping.roles', [
            'Direksi',
            'General Manager',
            'Regional Manager',
            'Product Manager',
            'Demand Planner',
            'Senior Area Manager',
            'Area Manager',
            'Medical Representative',
            'Sales Representative',
            'Admin IT',
            'Marketing Insight',
            'Super Admin',
        ]);

        // Urutkan role sesuai urutan standar, disusul role kustom baru
        $orderedMap = array_flip($orderedRoleNames);
        $allRoles = Role::with('permissions')->get();
        $roles = $allRoles->sortBy(function ($role) use ($orderedMap) {
            return isset($orderedMap[$role->name]) ? $orderedMap[$role->name] : (1000 + $role->id);
        })->values();

        $permissionGroups = [
            'Dashboard & Analisis Penjualan' => [
                [
                    'key'   => 'view-performance-overview',
                    'title' => 'Performance Overview',
                    'desc'  => 'KPI performa eksekutif utama tingkat nasional',
                    'icon'  => 'fas fa-chart-line text-primary',
                    'bg'    => 'symbol-light-primary',
                ],
                [
                    'key'   => 'view-selling-in',
                    'title' => 'Performance Selling In',
                    'desc'  => 'Grafik & data transaksi selling in nasional dan cabang',
                    'icon'  => 'fas fa-file-invoice-dollar text-warning',
                    'bg'    => 'symbol-light-warning',
                ],
                [
                    'key'   => 'view-selling-out',
                    'title' => 'Performance Selling Out',
                    'desc'  => 'Konsolidasi selling out, race chart, dan achievement',
                    'icon'  => 'fas fa-shopping-cart text-success',
                    'bg'    => 'symbol-light-success',
                ],
                [
                    'key'   => 'view-stock',
                    'title' => 'Monitoring Stock GPJ & Cabang',
                    'desc'  => 'Ketersediaan stok di GPJ dan gudang cabang',
                    'icon'  => 'fas fa-boxes text-dark',
                    'bg'    => 'symbol-light-dark',
                ],
            ],
            'Monitoring Operasional & Lapangan' => [
                [
                    'key'   => 'view-outlet-transaksi',
                    'title' => 'Monitoring Outlet Transaksi',
                    'desc'  => 'Riwayat transaksi & klasifikasi outlet',
                    'icon'  => 'fas fa-store text-info',
                    'bg'    => 'symbol-light-info',
                ],
                [
                    'key'   => 'view-kunjungan-realisasi',
                    'title' => 'Monitoring Kunjungan Vs Realisasi',
                    'desc'  => 'Korelasi target kunjungan sales vs realisasi penjualan',
                    'icon'  => 'fas fa-map-marked-alt text-danger',
                    'bg'    => 'symbol-light-danger',
                ],
                [
                    'key'   => 'view-detail-kunjungan',
                    'title' => 'Monitoring Detail Kunjungan',
                    'desc'  => 'Rincian checklist, catatan, dan foto kunjungan sales',
                    'icon'  => 'fas fa-clipboard-list text-primary',
                    'bg'    => 'symbol-light-primary',
                ],
            ],
            'Administrasi & Data Master' => [
                [
                    'key'   => 'view-data-master',
                    'title' => 'Akses Data Master',
                    'desc'  => 'Akses modul master data (User, Coverage, Produk)',
                    'icon'  => 'fas fa-database text-info',
                    'bg'    => 'symbol-light-info',
                ],
                [
                    'key'   => 'manage-data-master',
                    'title' => 'Input / Maintenance Data Master',
                    'desc'  => 'Izin kelola role, permission, dan maintenance data master',
                    'icon'  => 'fas fa-tools text-danger',
                    'bg'    => 'symbol-light-danger',
                ],
            ],
        ];

        $allPermissionKeys = [];
        foreach ($permissionGroups as $group) {
            foreach ($group as $item) {
                $allPermissionKeys[] = $item['key'];
            }
        }

        return view('page.role_permission.index', [
            'roles'             => $roles,
            'defaultRoleNames'  => $orderedRoleNames,
            'permissionGroups'  => $permissionGroups,
            'allPermissionKeys' => $allPermissionKeys,
        ]);
    }

    /**
     * Simpan pembaruan permission untuk satu role (Master-Detail).
     */
    public function updateRole(Request $request, Role $role)
    {
        $permissions = $request->input('permissions', []);
        if (!is_array($permissions)) {
            $permissions = [];
        }

        $role->syncPermissions($permissions);

        // Reset cache permission Spatie
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        if ($request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => "Hak akses role '{$role->name}' berhasil diperbarui.",
                'count'   => $role->permissions()->count(),
            ]);
        }

        return redirect()->route('roles-permissions.index', ['active_role_id' => $role->id])
            ->with('success', "Hak akses role '{$role->name}' berhasil disimpan.");
    }

    /**
     * Tambah Role Baru ke database secara dinamis via UI.
     */
    public function storeRole(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:100|unique:roles,name',
        ]);

        $roleName = trim($request->name);
        $role = Role::create([
            'name'       => $roleName,
            'guard_name' => 'web',
        ]);

        // Reset cache permission Spatie
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        if ($request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => "Role '{$role->name}' berhasil ditambahkan ke sistem.",
                'role'    => $role,
            ]);
        }

        return redirect()->route('roles-permissions.index', ['active_role_id' => $role->id])
            ->with('success', "Role '{$role->name}' berhasil ditambahkan ke sistem.");
    }

    /**
     * Hapus role kustom yang tidak digunakan lagi.
     */
    public function destroyRole(Request $request, Role $role)
    {
        $defaultRoles = config('roles_mapping.roles', []);
        if (in_array($role->name, $defaultRoles, true)) {
            $msg = "Role bawaan sistem '{$role->name}' tidak boleh dihapus.";
            if ($request->ajax()) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }
            return redirect()->back()->withErrors([$msg]);
        }

        // Cek apakah ada user yang masih terikat role ini
        $userCount = $role->users()->count();
        if ($userCount > 0) {
            $msg = "Role '{$role->name}' masih digunakan oleh {$userCount} pengguna. Harap ganti role pengguna terlebih dahulu.";
            if ($request->ajax()) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }
            return redirect()->back()->withErrors([$msg]);
        }

        $roleName = $role->name;
        $role->delete();

        // Reset cache permission Spatie
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        if ($request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => "Role '{$roleName}' berhasil dihapus.",
            ]);
        }

        return redirect()->route('roles-permissions.index')
            ->with('success', "Role '{$roleName}' berhasil dihapus.");
    }

    /**
     * Simpan pembaruan matriks permission untuk seluruh role (kompatibilitas route lama).
     */
    public function update(Request $request)
    {
        $matrix = $request->input('matrix', []);

        $roles = Role::all();
        foreach ($roles as $role) {
            $assignedPerms = isset($matrix[$role->id]) && is_array($matrix[$role->id])
                ? $matrix[$role->id]
                : [];

            $role->syncPermissions($assignedPerms);
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        return redirect()->route('roles-permissions.index')
            ->with('success', 'Matriks Role & Permission berhasil diperbarui.');
    }
}
