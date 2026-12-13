<?php

namespace Tests\Feature;

use App\Domains\Identity\Models\User;
use App\Domains\PanelConfig\Queries\ThemeManager;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class ThemeSystemTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        $this->seed(DemoDataSeeder::class);
    }

    public function test_theme_manager_discovers_available_themes(): void
    {
        $manager = app(ThemeManager::class);
        $available = $manager->available();

        $this->assertArrayHasKey('avionics', $available);
        $this->assertArrayHasKey('horizon', $available);
        $this->assertEquals('Avionics Telemetry', $available['avionics']['name']);
        $this->assertEquals('Horizon Modern', $available['horizon']['name']);
    }

    public function test_theme_manager_resolves_fallback_for_invalid_theme(): void
    {
        $manager = app(ThemeManager::class);
        $resolved = $manager->resolve();

        $this->assertEquals('avionics', $resolved['id']);
    }

    public function test_authenticated_user_can_switch_theme(): void
    {
        $user = User::where('username', 'admin')->first();

        $response = $this->actingAs($user)
            ->post(route('theme.switch'), [
                'theme' => 'horizon',
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('theme', 'horizon');
        $this->assertEquals('horizon', $user->fresh()->theme);
    }

    public function test_guest_can_switch_theme_in_session(): void
    {
        $response = $this->post(route('theme.switch'), [
            'theme' => 'horizon',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('theme', 'horizon');
    }

    public function test_switch_rejects_invalid_theme_name(): void
    {
        $response = $this->post(route('theme.switch'), [
            'theme' => 'non-existent-theme-xyz',
        ]);

        $response->assertSessionHasErrors(['theme']);
    }

    public function test_inertia_shares_panel_theme_metadata(): void
    {
        $user = User::where('username', 'admin')->first();
        $user->update(['theme' => 'horizon']);

        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertInertia(fn ($page) => $page
            ->has('panel.theme')
            ->where('panel.theme.id', 'horizon')
            ->has('panel.available_themes')
            ->where('auth.user.theme', 'horizon')
        );
    }

    public function test_theme_manager_skips_oversized_and_malformed_manifests(): void
    {
        $baseDir = resource_path('js/Themes');
        $tempDirs = [
            $oversizedDir = $baseDir.'/_test_oversized_theme',
            $nonStringIdDir = $baseDir.'/_test_nonstring_id',
            $invalidSlugDir = $baseDir.'/_test_invalid_slug',
            $mismatchedDir = $baseDir.'/_test_mismatch_dir',
            $badFieldDir = $baseDir.'/_test_bad_field',
        ];

        Log::spy();

        try {
            File::ensureDirectoryExists($oversizedDir);
            File::put($oversizedDir.'/theme.json', json_encode([
                'id' => '_test_oversized_theme',
                'name' => 'Oversized',
                'description' => str_repeat('a', 17000),
            ]));

            File::ensureDirectoryExists($nonStringIdDir);
            File::put($nonStringIdDir.'/theme.json', json_encode([
                'id' => ['nested'],
                'name' => 'Bad ID Type',
            ]));

            File::ensureDirectoryExists($invalidSlugDir);
            File::put($invalidSlugDir.'/theme.json', json_encode([
                'id' => '../escape',
                'name' => 'Bad Slug',
            ]));

            File::ensureDirectoryExists($mismatchedDir);
            File::put($mismatchedDir.'/theme.json', json_encode([
                'id' => 'different_slug',
                'name' => 'Mismatched Dir',
            ]));

            File::ensureDirectoryExists($badFieldDir);
            File::put($badFieldDir.'/theme.json', json_encode([
                'id' => '_test_bad_field',
                'name' => ['not-a-string'],
            ]));

            $available = app(ThemeManager::class)->available();

            $this->assertArrayHasKey('avionics', $available);
            $this->assertArrayNotHasKey('_test_oversized_theme', $available);
            $this->assertArrayNotHasKey('../escape', $available);
            $this->assertArrayNotHasKey('different_slug', $available);
            $this->assertArrayNotHasKey('_test_bad_field', $available);

            Log::shouldHaveReceived('warning')->atLeast()->times(5);
        } finally {
            foreach ($tempDirs as $dir) {
                File::deleteDirectory($dir);
            }
        }
    }
}
