<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Acl\Models\ResellerAclProfile;
use Illuminate\Database\Seeder;

class ResellerAclProfileSeeder extends Seeder
{
    public function run(): void
    {
        ResellerAclProfile::firstOrCreate(
            ['slug' => 'basic-reseller'],
            [
                'name' => 'Basic Reseller',
                'description' => 'Standard reseller tier: manage child users, domains, databases, backups, mail, and assign global packages. No impersonation, deployments, or custom package creation.',
                'permissions' => ResellerPermission::basicPreset(),
                'is_system' => true,
            ],
        );

        ResellerAclProfile::firstOrCreate(
            ['slug' => 'agency-full'],
            [
                'name' => 'Agency Full',
                'description' => 'Full agency reseller tier: includes user impersonation, zero-downtime deployments, and reseller-scoped package management.',
                'permissions' => ResellerPermission::agencyFullPreset(),
                'is_system' => true,
            ],
        );
    }
}
