<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// TomYum: what the replay checks found, kept when they ran (the game server's circleguard plugin writes both tables) for
// the staff panel. A row per check; flagged plays also get their evidence (moments, the top play matched, a PNG). The
// plugin keeps them bounded (evidence under a size cap, old rows dropped).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tomyum_circleguard_checks', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('score_id'); // scores.id, or a Relax/Autopilot play's id (TomYumModeScores)
            $table->unsignedInteger('user_id');
            $table->string('username', 32);
            $table->unsignedInteger('beatmap_id');
            $table->unsignedTinyInteger('ruleset');
            $table->string('mods', 64);
            $table->boolean('stable');
            $table->string('map', 255);
            $table->double('accuracy');
            $table->double('pp')->nullable();
            $table->unsignedTinyInteger('pass'); // 0 on demand (/scan), 1 this server's top plays, 2 osu!'s
            $table->unsignedTinyInteger('risk');
            $table->unsignedTinyInteger('restrict_risk')->nullable();
            $table->double('ml_probability')->nullable();
            $table->string('action', 16); // none, reported, restricted, unchecked
            $table->string('requested_by', 64)->nullable();
            $table->text('reasons'); // JSON array
            $table->mediumText('verdict'); // JSON: what circleguard measured
            $table->boolean('has_evidence')->default(false);
            $table->dateTime('created_at');

            $table->index(['user_id', 'id']);
            $table->index('score_id');
            $table->index('created_at');
        });

        Schema::create('tomyum_circleguard_evidence', function (Blueprint $table) {
            $table->unsignedBigInteger('check_id')->primary(); // tomyum_circleguard_checks.id
            $table->mediumText('moments'); // JSON: [{kind, time, frame, x, y, value, detail}]
            $table->unsignedInteger('moments_total');
            $table->text('reference')->nullable(); // JSON: {score_id, username, distance, matched, overlaid}
            $table->text('frametime_histogram')->nullable(); // JSON: {"16": frames, …, "41+": frames}
            $table->binary('image')->nullable(); // PNG
            $table->unsignedInteger('image_bytes');
            $table->dateTime('created_at');
        });
        // Laravel's binary() is a BLOB (64 KB); an image can be larger.
        DB::statement('ALTER TABLE tomyum_circleguard_evidence MODIFY image MEDIUMBLOB NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('tomyum_circleguard_evidence');
        Schema::dropIfExists('tomyum_circleguard_checks');
    }
};
