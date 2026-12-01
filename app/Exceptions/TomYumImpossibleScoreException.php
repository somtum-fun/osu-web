<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\Solo\Score;

/**
 * TomYum: a submitted play that can't have happened (numbers no client sends, or more than the map has room for). The
 * player gets the same refusal as any invalid submission; the controller keeps a record for staff
 * (TomYumScoreEvidence). The message stays the public one.
 */
class TomYumImpossibleScoreException extends InvariantException
{
    /**
     * @param string $evidenceCode lazer.* code
     * @param list<array{field: string, value: mixed, limit: mixed, text: string}> $details what broke
     */
    public function __construct(
        string $message,
        public readonly string $evidenceCode,
        public readonly array $details = [],
        public ?Score $score = null,
    ) {
        parent::__construct($message);
    }

    /** One broken value, in the evidence's shape. */
    public static function detail(string $field, mixed $value, mixed $limit, string $text): array
    {
        return ['field' => $field, 'value' => $value, 'limit' => $limit, 'text' => $text];
    }
}
