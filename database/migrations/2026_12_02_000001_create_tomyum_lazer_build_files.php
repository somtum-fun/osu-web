<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// TomYum: each TumThai release's game-files digests, one per platform (the manifest's files_hashes, written by
// tomyum:lazer-builds). A play's files_hash must be one of them: see App\Libraries\TomYumLazerFiles.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tomyum_lazer_build_files', function (Blueprint $table) {
            $table->unsignedMediumInteger('build_id'); // osu_builds.build_id
            $table->string('platform', 16);
            $table->char('files_hash', 64);
            $table->timestamp('created_at')->useCurrent();

            $table->primary(['build_id', 'platform']);
            $table->index('files_hash');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tomyum_lazer_build_files');
    }
};
