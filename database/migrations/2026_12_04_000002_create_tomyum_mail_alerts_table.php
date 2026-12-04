<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// TomYum: inbound mail from @ppy.sh (any address). Kept out of the support ticket system (no ticket row, no auto-reply,
// no email body or attachments stored here) so the Discord bot can alert staff immediately and remind if unhandled.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tomyum_mail_alerts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('mail_message_id', 191)->unique();
            $table->string('from_address', 255);
            $table->string('from_name', 255)->nullable();
            $table->string('to_address', 500);
            $table->string('subject', 255);
            $table->boolean('verified')->default(false);
            $table->string('auth_summary', 255)->nullable();
            $table->string('flags', 255)->nullable();
            $table->string('status', 32)->default('open');
            $table->unsignedBigInteger('handled_by_discord_id')->nullable();
            $table->string('handled_by_name', 128)->nullable();
            $table->string('note', 500)->nullable();
            $table->dateTime('received_at');
            $table->dateTime('announced_at')->nullable();
            $table->dateTime('reminded_6h_at')->nullable();
            $table->dateTime('reminded_24h_at')->nullable();
            $table->timestamps();

            $table->index('announced_at');
            $table->index(['status', 'verified', 'received_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tomyum_mail_alerts');
    }
};
