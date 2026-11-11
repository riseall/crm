<?php

namespace App\Http\Controllers;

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
            'role' => 'required|string',
        ]);

        $roleName = $request->input('role');
        $roleExists = Role::where('name', $roleName)->exists();

        if ($roleExists) {
            session(['simulated_role' => $roleName]);
            session()->forget('simulated_coverage_id');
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

