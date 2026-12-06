<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// TomYum: each platform's osu.Game.dll MD5 alongside its files_hash in tomyum_lazer_build_files, because GHA
// builds each desktop platform on a separate runner with a distinct osu.Game.dll MD5.
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('tomyum_lazer_build_files', 'version_hash')) {
            Schema::table('tomyum_lazer_build_files', function (Blueprint $table) {
                $table->char('files_hash', 64)->nullable()->change();
                $table->char('version_hash', 32)->nullable()->after('files_hash');
                $table->index('version_hash');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('tomyum_lazer_build_files', 'version_hash')) {
            Schema::table('tomyum_lazer_build_files', function (Blueprint $table) {
                $table->dropIndex(['version_hash']);
                $table->dropColumn('version_hash');
            });
        }
    }
};
