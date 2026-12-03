{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
{{-- TomYum: builds the servers didn't recognise (TomYumUnknownBuilds), newest last-seen first. Read-only. --}}
<div class="tomyum-panel__card" id="unknown-builds">
    <h2>
        <i class="fas fa-question-circle"></i>Unknown builds
        @if (count($unknownBuilds) === 0)
            <span class="tomyum-panel__badge">NONE</span>
        @else
            <span class="tomyum-panel__badge tomyum-panel__badge--warn">{{ count($unknownBuilds) }}</span>
        @endif
    </h2>
    <p class="tomyum-panel__hint">
        Client builds the servers didn't recognise, one row per build: how often it was seen, when first and last, and the
        last player. Expected right after a release until its hashes are added; anything else is worth a look (an old,
        self-built or modified client). Counts are approximate (repeat sightings are summed once a minute; TumThai plays at
        most once a minute per player). Rows go away 180 days after they were last seen. This list only reads: adding a
        build is done where that list lives (pkms: the registry above; TumThai module/native hashes: the server's
        environment; TumThai releases: the release flow).
    </p>
    @if (count($unknownBuilds) > 0)
        <table class="tomyum-panel__table">
            <thead>
                <tr>
                    <th style="width: 110px">kind</th>
                    <th>build</th>
                    <th style="width: 70px">count</th>
                    <th style="width: 150px">first seen (UTC)</th>
                    <th style="width: 150px">last seen (UTC)</th>
                    <th style="width: 140px">last player</th>
                    <th>last client</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($unknownBuilds as $build)
                    <tr>
                        <td title="{{ App\Libraries\TomYumUnknownBuilds::KINDS[$build['kind']] ?? '' }}"><code>{{ $build['kind'] }}</code></td>
                        <td><code style="word-break: break-all">{{ $build['id'] }}</code></td>
                        <td>{{ i18n_number_format($build['count']) }}</td>
                        <td>{{ gmdate('Y-m-d H:i', $build['first_seen']) }}</td>
                        <td>{{ gmdate('Y-m-d H:i', $build['last_seen']) }}</td>
                        <td>
                            @if ($build['last_user_id'] > 0)
                                <a href="{{ route('panel.admin.users.show', ['user' => $build['last_user_id']]) }}">{{ $unknownBuildUsers[$build['last_user_id']] ?? '#'.$build['last_user_id'] }}</a>
                            @else
                                -
                            @endif
                        </td>
                        <td><span style="word-break: break-all">{{ $build['last_client'] ?? '' }}</span></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
