<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('waf_global_settings', function (Blueprint $table) {
            $table->id();
            $table->string('mode', 20)->default('detection_only');
            $table->unsignedTinyInteger('paranoia_level')->default(1);
            $table->unsignedTinyInteger('detection_paranoia_level')->default(0);
            $table->unsignedSmallInteger('anomaly_inbound_threshold')->default(5);
            $table->unsignedSmallInteger('anomaly_outbound_threshold')->default(4);
            $table->unsignedBigInteger('request_body_limit')->default(13107200);
            $table->unsignedBigInteger('request_body_no_files_limit')->default(1048576);
            $table->boolean('response_inspection_enabled')->default(false);
            $table->json('global_disabled_rule_ids')->nullable();
            $table->string('sync_status', 20)->default('synced');
            $table->text('last_error')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();
        });

        Schema::create('waf_domain_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('domain_id')->unique()->constrained('domains')->cascadeOnDelete();
            $table->string('mode', 20)->default('inherit');
            $table->json('disabled_rule_ids')->nullable();
            $table->boolean('allow_htaccess_override')->default(false);
            $table->string('sync_status', 20)->default('synced');
            $table->text('last_error')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();
        });

        Schema::create('waf_uri_exclusions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('domain_id')->constrained('domains')->cascadeOnDelete();
            $table->unsignedInteger('modsec_rule_id')->unique();
            $table->string('uri_prefix', 256);
            $table->unsignedInteger('rule_id');
            $table->string('reason', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['domain_id', 'uri_prefix', 'rule_id'], 'waf_uri_exclusions_domain_uri_rule_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('waf_uri_exclusions');
        Schema::dropIfExists('waf_domain_settings');
        Schema::dropIfExists('waf_global_settings');
    }
};
