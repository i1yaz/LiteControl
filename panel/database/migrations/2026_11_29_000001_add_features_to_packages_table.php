<?php

declare(strict_types=1);

use App\Domains\HostingPlans\Enums\PanelFeature;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table): void {
            $table->json('features')->nullable()->after('max_email_accounts');
        });

        $defaultFeatures = json_encode(PanelFeature::defaults(), JSON_THROW_ON_ERROR);
        $unlimitedFeatures = json_encode(PanelFeature::allEnabled(), JSON_THROW_ON_ERROR);

        DB::table('packages')->select('id', 'name', 'features')->orderBy('id')->chunkById(100, function ($packages) use ($defaultFeatures, $unlimitedFeatures): void {
            foreach ($packages as $package) {
                if ($package->features !== null) {
                    continue;
                }

                $isUnlimited = strtolower(trim((string) $package->name)) === 'unlimited';

                DB::table('packages')
                    ->where('id', $package->id)
                    ->update([
                        'features' => $isUnlimited ? $unlimitedFeatures : $defaultFeatures,
                    ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table): void {
            $table->dropColumn('features');
        });
    }
};
