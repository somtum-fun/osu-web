<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// TomYum: a per-player exception set by staff (TomYum reads and writes it; the panel asks TomYum), with an optional end.
return new class extends Migration
{
    private const COLUMNS = ['ac_exempt_at', 'ac_exempt_until', 'ac_exempt_reason', 'ac_exempt_by'];

    public function up(): void
    {
        if (Schema::hasColumn('tomyum_account_flags', 'ac_exempt_at')) {
            return;
        }

        Schema::table('tomyum_account_flags', function (Blueprint $table) {
            $table->dateTime('ac_exempt_at')->nullable();
            $table->dateTime('ac_exempt_until')->nullable();
            $table->string('ac_exempt_reason', 255)->nullable();
            $table->unsignedInteger('ac_exempt_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tomyum_account_flags', fn (Blueprint $table) => $table->dropColumn(static::COLUMNS));
    }
};
