<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Safe additive seeder for an existing installation; never resets role grants. */
class WebsiteLeadPermissionSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (['view' => 'Xem yêu cầu website', 'manage' => 'Quản lý yêu cầu website', 'receive' => 'Nhận tư vấn website'] as $suffix => $name) {
                $permission = Permission::query()->firstOrCreate(['code' => 'leads.website.'.$suffix], ['name' => $name, 'module' => 'website_leads']);
                $roles = ['OWNER', 'ADMIN', 'SALES_MANAGER'];
                if ($suffix !== 'receive') {
                    $roles[] = 'EXECUTIVE_ASSISTANT';
                }
                if ($suffix !== 'manage') {
                    $roles[] = 'SALES_STAFF';
                }
                foreach (Role::query()->whereIn('code', $roles)->get() as $role) {
                    DB::table('role_permissions')->insertOrIgnore(['role_id' => $role->id, 'permission_id' => $permission->id,
                        'data_scope' => $role->code === 'SALES_STAFF' ? 'OWN' : 'ORGANIZATION', 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        });
    }
}
