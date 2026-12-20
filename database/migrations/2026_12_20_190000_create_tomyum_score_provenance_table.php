<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('tomyum_score_provenance')) {
            return;
        }

        Schema::create('tomyum_score_provenance', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('score_source', 16);
            $table->unsignedBigInteger('score_id');
            $table->unsignedBigInteger('score_token_id')->nullable();
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('beatmap_id');
            $table->unsignedSmallInteger('ruleset_id');
            $table->string('mods_summary', 128)->nullable();
            $table->double('pp')->nullable();
            $table->boolean('passed')->default(true);
            $table->string('client_family', 48);
            $table->string('client_version', 64)->nullable();
            $table->string('version_hash', 64)->nullable();
            $table->string('machine_id_hash', 64)->nullable();
            $table->string('machine_display', 255)->nullable();
            $table->string('ip_hash', 32)->nullable();
            $table->string('tablet_summary', 255)->nullable();
            $table->text('input_details_json')->nullable();
            $table->string('ac_verdict', 32);
            $table->unsignedBigInteger('ac_findings')->default(0);
            $table->string('ac_guard_build', 96)->nullable();
            $table->text('ac_snapshot_json')->nullable();
            $table->boolean('flagged_at_time')->default(false);
            $table->dateTime('created_at');

            $table->unique(['score_source', 'score_id'], 'tomyum_score_prov_source_score_unique');
            $table->index('score_id', 'tomyum_score_prov_score_id_idx');
            $table->index('score_token_id', 'tomyum_score_prov_token_id_idx');
            $table->index(['user_id', 'created_at'], 'tomyum_score_prov_user_created_idx');
            $table->index('beatmap_id', 'tomyum_score_prov_beatmap_idx');
            $table->index(['machine_id_hash', 'created_at'], 'tomyum_score_prov_machine_idx');
            $table->index('ip_hash', 'tomyum_score_prov_ip_idx');
            $table->index(['flagged_at_time', 'created_at'], 'tomyum_score_prov_flagged_idx');
            $table->index('created_at', 'tomyum_score_prov_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tomyum_score_provenance');
    }
};
