<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// TomYum: plays kept back for staff review. TomYum writes the rows and makes the decisions (the panel asks it to);
// the website reads them. While a score is held its scores row is ranked=0 with no pp (so the search index, and with it
// leaderboards, profile bests and first places, leave it out), and the website's own listings skip it too.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tomyum_held_scores', function (Blueprint $table) {
            $table->unsignedBigInteger('score_id')->primary(); // scores.id
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('beatmap_id');
            $table->unsignedSmallInteger('ruleset_id');
            $table->unsignedBigInteger('tomyum_score_id')->nullable();
            $table->json('reasons');
            $table->float('would_be_pp')->nullable();
            $table->unsignedBigInteger('circleguard_check_id')->nullable();
            $table->timestamp('held_at')->useCurrent();
            $table->timestamp('expires_at')->nullable();
            $table->enum('status', ['held', 'approved', 'rejected', 'expired'])->default('held');
            $table->unsignedInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();

            $table->index(['status', 'held_at']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tomyum_held_scores');
    }
};
