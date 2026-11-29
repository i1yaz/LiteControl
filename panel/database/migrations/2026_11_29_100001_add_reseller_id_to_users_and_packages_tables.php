<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('reseller_id')
                ->nullable()
                ->after('package_id')
                ->constrained('users')
                ->restrictOnDelete();
        });

        Schema::table('packages', function (Blueprint $table): void {
            $table->foreignId('reseller_id')
                ->nullable()
                ->after('id')
                ->constrained('users')
                ->restrictOnDelete();

            $table->dropUnique(['name']);
            $table->unique(['reseller_id', 'name'], 'packages_reseller_id_name_unique');
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table): void {
            $table->dropUnique('packages_reseller_id_name_unique');
            $table->unique('name');
            $table->dropConstrainedForeignId('reseller_id');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('reseller_id');
        });
    }
};
