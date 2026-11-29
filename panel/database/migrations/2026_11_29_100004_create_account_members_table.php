<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_owner_id')
                ->constrained('users')
                ->cascadeOnDelete();
            $table->foreignId('member_user_id')
                ->unique()
                ->constrained('users')
                ->cascadeOnDelete();
            $table->string('role', 32);
            $table->string('status', 32)->default('active');
            $table->foreignId('invited_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();

            $table->index(['account_owner_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_members');
    }
};
