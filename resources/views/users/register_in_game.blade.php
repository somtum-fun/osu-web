{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
{{-- TomYum: sign-up is in the game only (users/create and /register show this; old clients' p/register gets its own text). --}}
@php
    $faqUrl = wiki_url('FAQ', 'en').'#registration';
@endphp
@extends('master', ['titlePrepend' => 'Create an account'])

@section('content')
    @include('layout._page_header_v4')

    {{-- TomYum: laid out like the Rules pages (tomyum-legal). --}}
    <div class="osu-page osu-page--generic">
        <div class="tomyum-legal">
            @if ($GLOBALS['cfg']['osu']['user']['registration_mode']['client'] && ($legacyClient ?? false))
            {{-- TomYum: an old (2008-2015) client's "create account" link (p/register). --}}
            <h1 class="tomyum-legal__title">Old osu! clients can't create accounts</h1>

            <div class="tomyum-legal__body tomyum-legal__body--spaced">
                <p>
                    Make yours once in TumThai (Somtum Launcher → TumThai), then log in to this client with the
                    same name and password.
                </p>

                <p>
                    <a class="btn-osu-big btn-osu-big--rounded-thin" href="{{ route('download') }}">
                        <i class="fas fa-download"></i> Download
                    </a>
                </p>

                <p>
                    More help: <a href="{{ $faqUrl }}">How do I make an account?</a> in the FAQ.
                </p>
            </div>
            @elseif ($GLOBALS['cfg']['osu']['user']['registration_mode']['client'])
            <h1 class="tomyum-legal__title">Accounts can't be made on the website</h1>

            <div class="tomyum-legal__body tomyum-legal__body--spaced">
                <p>
                    Account registration can't be done here. Please read
                    <a href="{{ $faqUrl }}">How do I make an account?</a> in the FAQ.
                </p>
            </div>
            @else
            {{-- TomYum: sign-up closed in the game too: nowhere else to send them. --}}
            <h1 class="tomyum-legal__title">Registration is closed</h1>

            <div class="tomyum-legal__body tomyum-legal__body--spaced">
                <p>{{ osu_trans('users.store.closed') }}</p>
            </div>
            @endif
        </div>
    </div>
@endsection
