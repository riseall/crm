<?php

namespace App\Http\Controllers;

use App\Services\CoverageAccessService;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Role;

class SimulationController extends Controller
{
    /**
     * Switch current user role in session for simulation.
     */
    public function switchRole(Request $request)
    {
        $request->validate([
            'role'        => 'required|string',
            'coverage_id' => 'nullable|string',
        ]);

        $roleName = $request->input('role');
        $role = Role::where('name', $roleName)->first();

        if ($role) {
            session(['simulated_role' => $roleName]);

            if ($request->filled('coverage_id')) {
                session(['simulated_coverage_id' => $request->input('coverage_id')]);
            } else {
                session()->forget('simulated_coverage_id');
            }

            // Role Area / Field
            $fieldRoles = [
                'Senior Area Manager',
                'Area Manager',
                'Medical Representative',
                'Sales Representative',
            ];

            $isFieldRole = in_array($roleName, $fieldRoles, true)
                || !in_array($roleName, CoverageAccessService::MANAGEMENT_KP_ROLE_NAMES, true);

            // Jika beralih ke role area / field, langsung arahkan ke Dashboard Performance Selling Out
            if ($isFieldRole) {
                return redirect()->route('dashboard.index');
            }

            // Jika beralih ke role non-admin saat berada di halaman master/pengaturan
            if (!$role->hasPermissionTo('manage-data-master')) {
                $referer = (string) $request->header('referer');
                if (strpos($referer, 'roles-permissions') !== false) {
                    return redirect()->route('performance-overview.index');
                }
            }
        }

        return redirect()->back();
    }

    /**
     * Switch simulated coverage for current role.
     */
    public function switchCoverage(Request $request)
    {
        $request->validate([
            'coverage_id' => 'required|string',
        ]);

        $coverageId = $request->input('coverage_id');
        $cov = \App\Models\Mapping::where('id_coverage', $coverageId)->first();

        if ($cov) {
            session(['simulated_coverage_id' => $cov->id_coverage]);
        }

        return redirect()->back();
    }

    /**
     * Reset simulated role back to real user role.
     */
    public function resetRole()
    {
        session()->forget(['simulated_role', 'simulated_coverage_id']);

        return redirect()->back();
    }
}

