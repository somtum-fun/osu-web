<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// TomYum: which stable client set a website score (its "Played on" on the score page). TomYum writes a row when it
// copies a stable play here: the version the client logged in with, and its kind (somtum-client, legacy or stable).
// Lazer plays don't need one (scores.build_id); scores from before this was recorded have none.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tomyum_score_clients', function (Blueprint $table) {
            $table->unsignedBigInteger('score_id')->primary(); // scores.id
            $table->string('build', 64);
            $table->string('kind', 16);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tomyum_score_clients');
    }
};
