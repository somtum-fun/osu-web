<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Console\Commands;

use App\Libraries\TomYumClientUnlock;
use Illuminate\Console\Command;

class TomYumPartnerReleasesSync extends Command
{
    protected $signature = 'tomyum:partner-releases-sync {--force : Re-inspect latest release even if tag was already seen}';

    protected $description = 'Check tracked Partner Client GitHub repositories for new releases and queue or auto-whitelist verified hashes.';

    public function handle(): int
    {
        $logs = TomYumClientUnlock::syncTrackedReleases((bool) $this->option('force'));
        foreach ($logs as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }
}
