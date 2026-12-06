<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Services\AuditLogger;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            DB::select('SELECT pg_advisory_xact_lock(7420195)');
            $names = collect(config('permissions'))->flatten()->unique()->values();
            $existing = Permission::whereIn('name', $names)->pluck('id', 'name');
            $missing = $names->diff($existing->keys());
            if ($missing->isNotEmpty()) {
                Permission::insertOrIgnore($missing->map(fn (string $name) => [
                    'name' => $name, 'created_at' => now(), 'updated_at' => now(),
                ])->all());
                $existing = Permission::whereIn('name', $names)->pluck('id', 'name');
            }
            foreach (config('permissions') as $name => $permissions) {
                $role = Role::firstOrCreate(['name' => $name]);
                $before = $role->permissions()->pluck('name')->sort()->values()->all();
                $ids = [];
                foreach ($permissions as $permission) {
                    $ids[] = $existing[$permission];
                }
                $role->permissions()->sync($ids);
                sort($permissions);
                if ($role->wasRecentlyCreated || $before !== $permissions) {
                    app(AuditLogger::class)->record(null, 'role.permissions.seeded', 'role', (string) $role->id,
                        ['permissions' => $before], ['permissions' => $permissions], 'Phase 0 permission configuration');
                }
            }
        });
    }
}
