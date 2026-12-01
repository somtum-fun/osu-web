<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// TomYum: records kept for staff review (written by the game server and by the website), with an expiry.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tomyum_score_evidence', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id');
            $table->enum('client', ['stable', 'lazer']);
            $table->unsignedSmallInteger('ruleset_id');
            $table->unsignedSmallInteger('game_mode')->nullable();
            $table->unsignedInteger('beatmap_id')->nullable();
            $table->char('beatmap_md5', 32)->nullable();
            $table->string('reason', 512);
            $table->string('code', 48);
            $table->json('details')->nullable();
            $table->mediumText('payload');
            $table->char('payload_sha256', 64);
            $table->string('client_info', 255)->nullable();
            $table->string('ip', 45)->nullable();
            $table->boolean('has_replay')->default(false);
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('expires_at')->nullable();
            $table->enum('status', ['open', 'dismissed'])->default('open');
            $table->unsignedInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();

            $table->unique(['user_id', 'payload_sha256']);
            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tomyum_score_evidence');
    }
};
