<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Libraries\TomYumFlagHistory;
use App\Models\User;
use Auth;
use Request;

/** TomYum: what the client checks reported, as history only (GMT panel). Nothing here acts on anyone. */
class FlagHistoryController extends Controller
{
    public function __construct()
    {
        parent::__construct();

        $this->middleware(function ($request, $next) {
            $this->ensure(static::canUseGmt(Auth::user()));

            return $next($request);
        });
    }

    public function index()
    {
        $name = presence(trim((string) Request::input('player')));
        $player = $name === null ? null : (ctype_digit($name) ? User::find((int) $name) : User::lookupWithHistory($name, 'username'));
        $date = fn (string $key) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) Request::input($key)) === 1 ? Request::input($key) : null;
        $filters = [
            'user' => $player?->getKey(),
            'bits' => presence(trim((string) Request::input('bits'))),
            'client' => presence(Request::input('client')),
            'source' => presence(Request::input('source')),
            'since' => $date('since'),
            'until' => $date('until'),
            'before' => ctype_digit((string) Request::input('before')) ? (int) Request::input('before') : null,
        ];
        $page = $name !== null && $player === null
            ? ['available' => true, 'entries' => [], 'next' => null, 'error' => "There's no player called \"{$name}\"."]
            : TomYumFlagHistory::fetch(Auth::user(), $filters);

        return ext_view('panel.flag_history.index', [
            'name' => $name,
            'player' => $player,
            'filters' => $filters,
            ...$page,
        ]);
    }
}
