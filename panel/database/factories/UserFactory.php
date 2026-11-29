<?php

namespace Database\Factories;

use App\Domains\HostingPlans\Enums\PanelFeature;
use App\Domains\HostingPlans\Models\Package;
use App\Domains\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected $model = User::class;

    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'package_id' => fn () => Package::firstOrCreate(
                ['name' => 'Default'],
                [
                    'disk_quota_mb' => 10240,
                    'bandwidth_mb' => 102400,
                    'max_domains' => 5,
                    'max_subdomains' => 10,
                    'max_databases' => 5,
                    'max_ftp_accounts' => 5,
                    'max_email_accounts' => 10,
                    'features' => PanelFeature::defaults(),
                ],
            )->id,
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * Create a user with package_id = null (for fail-closed feature/quota tests).
     */
    public function withoutPackage(): static
    {
        return $this->state(fn (array $attributes) => [
            'package_id' => null,
        ]);
    }
}
