<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reseller_acl_profiles', function (Blueprint $table): void {
            $table->id();
            $table->string('name')->unique();
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->json('permissions');
            $table->boolean('is_system')->default(false);
            $table->timestamps();
        });

        Schema::create('reseller_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')
                ->unique()
                ->constrained('users')
                ->cascadeOnDelete();
            $table->foreignId('acl_profile_id')
                ->nullable()
                ->constrained('reseller_acl_profiles')
                ->nullOnDelete();
            $table->json('permission_overrides')->nullable();
            $table->json('allowed_features')->nullable();
            $table->integer('max_users')->nullable();
            $table->unsignedBigInteger('max_disk_mb')->nullable();
            $table->unsignedBigInteger('max_bandwidth_mb')->nullable();
            $table->boolean('allow_overselling')->default(false);
            $table->timestamps();
        });

        $now = now();

        DB::table('reseller_acl_profiles')->insertOrIgnore([
            [
                'name' => 'Basic Reseller',
                'slug' => 'basic-reseller',
                'description' => 'Standard reseller tier: manage child users, domains, databases, backups, mail, and assign global packages. No impersonation, deployments, or custom package creation.',
                'permissions' => json_encode([
                    'users.view',
                    'users.create',
                    'users.update',
                    'users.suspend',
                    'users.delete',
                    'domains.create',
                    'domains.update',
                    'domains.delete',
                    'packages.assign',
                    'databases.manage',
                    'backups.manage',
                    'mail.manage',
                ], JSON_THROW_ON_ERROR),
                'is_system' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'Agency Full',
                'slug' => 'agency-full',
                'description' => 'Full agency reseller tier: includes user impersonation, zero-downtime deployments, and reseller-scoped package management.',
                'permissions' => json_encode([
                    'users.view',
                    'users.create',
                    'users.update',
                    'users.suspend',
                    'users.delete',
                    'users.impersonate',
                    'domains.create',
                    'domains.update',
                    'domains.delete',
                    'domains.deploy',
                    'packages.manage',
                    'packages.assign',
                    'databases.manage',
                    'backups.manage',
                    'mail.manage',
                ], JSON_THROW_ON_ERROR),
                'is_system' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('reseller_profiles');
        Schema::dropIfExists('reseller_acl_profiles');
    }
};
