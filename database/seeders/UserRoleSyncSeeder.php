<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class UserRoleSyncSeeder extends Seeder
{
    public function run(): void
    {
        $rolesMap = DB::table('roles')->pluck('id', 'name');

        // All role IDs except "Super Admin"
        $nonSuperAdminRoleIds = $rolesMap->except('Super Admin')->values()->toArray();
        $superAdminRoleId     = $rolesMap->get('Super Admin');

        // 1. Assign ALL non-"Super Admin" roles to every non-"Super Admin" user
        User::where('role', '!=', 'Super Admin')
            ->chunk(100, function ($users) use ($nonSuperAdminRoleIds) {
                foreach ($users as $user) {
                    // syncWithoutDetaching prevents duplicate pivot rows
                    $user->roles()->syncWithoutDetaching($nonSuperAdminRoleIds);
                }
            });

        // 2. For "Super Admin" users: log their existing pivot entries (do NOT modify roles)
        if ($superAdminRoleId) {
            User::where('role', 'Super Admin')
                ->chunk(100, function ($users) use ($superAdminRoleId) {
                    foreach ($users as $user) {
                        // Insert the Super Admin role into pivot (no duplicates)
                        $user->roles()->syncWithoutDetaching([$superAdminRoleId]);

                        // Now log what's in the pivot for this Super Admin
                        $pivotRows = DB::table('role_user')
                            ->where('user_id', $user->id)
                            ->get();

                        Log::info('Super Admin pivot table synced', [
                            'user_id'     => $user->id,
                            'email'       => $user->email,
                            'pivot_roles' => $pivotRows->pluck('role_id')->toArray(),
                        ]);
                    }
                });
        }
    }
}
