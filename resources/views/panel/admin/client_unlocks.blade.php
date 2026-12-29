{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
@php
    $tabs = [
        'pending' => 'Pending ('.$counts['pending'].')',
        'approved' => 'Unlocked ('.$counts['approved'].')',
        'liveplay_required' => 'Liveplay required ('.$counts['liveplay_required'].')',
        'revoked' => 'Revoked ('.$counts['revoked'].')',
        'all' => 'All ('.$counts['all'].')',
    ];
@endphp
@extends('master', ['titlePrepend' => 'Client unlocks'])

@section('content')
    @include('panel._header', ['crumbs' => [
        ['url' => route('panel.admin.index'), 'title' => 'Admin panel'],
        ['title' => 'Client unlocks'],
    ]])
    <div class="osu-page osu-page--admin tomyum-panel">
        <div class="tomyum-panel__card">
            <h2><i class="fas fa-unlock-alt"></i>Custom Client Unlocks (Admin-only)</h2>
            <p class="tomyum-panel__hint">
                Player self-service requests are currently <b>{{ App\Libraries\TomYumClientUnlock::selfServiceEnabled() ? 'enabled' : 'hidden (admin-only)' }}</b>.
                Admins can grant, require a liveplay, or revoke custom-client access per player below or from their <a href="{{ route('panel.admin.index') }}">Admin user page</a>, choosing <b>osu!(lazer)</b>, <b>osu!(stable)</b>, or <b>Both</b>.
            </p>
            <div class="tomyum-panel__row" style="gap: 8px; flex-wrap: wrap; margin-top: 10px">
                @foreach ($tabs as $key => $label)
                    <a
                        class="btn-osu-big btn-osu-big--rounded-small {{ $filter === $key ? '' : 'btn-osu-big--panel-secondary' }}"
                        href="{{ route('panel.admin.client-unlocks.index', ['status' => $key]) }}"
                    >{{ $label }}</a>
                @endforeach
            </div>
        </div>

        <div class="tomyum-panel__card">
            <h2><i class="fas fa-user-check"></i>Direct Admin Unlock (Any Player)</h2>
            <p class="tomyum-panel__hint">
                Grant, require a liveplay, or revoke custom-client access directly by username or user ID—even if the player hasn't submitted a request or linked osu!/Discord yet.
            </p>
            <form method="POST" action="{{ route('panel.admin.client-unlocks.grant') }}" class="tomyum-panel__row" style="align-items: flex-end; flex-wrap: wrap; gap: 10px">
                @csrf
                <input type="hidden" name="return_filter" value="{{ $filter }}">
                <label class="input-container tomyum-panel__field" style="flex: 0 1 200px">
                    <span class="input-container__label">Username or User ID</span>
                    <input class="input-text" type="text" name="target" placeholder="e.g. KayotoRahn or 550" required>
                </label>
                <label class="input-container tomyum-panel__field" style="flex: 0 1 180px">
                    <span class="input-container__label">Client target</span>
                    <select class="input-text" name="client_scope">
                        @foreach (App\Libraries\TomYumClientUnlock::SCOPES as $scopeKey => $scopeLabel)
                            <option value="{{ $scopeKey }}">{{ $scopeLabel }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="input-container tomyum-panel__field" style="flex: 0 1 180px">
                    <span class="input-container__label">Client name</span>
                    <input class="input-text" type="text" name="client_name" value="Morasooma" maxlength="64">
                </label>
                <label class="input-container tomyum-panel__field" style="flex: 1 1 240px">
                    <span class="input-container__label">Staff note (optional)</span>
                    <input class="input-text" type="text" name="staff_note" placeholder="Unlocked by admin…" maxlength="1500">
                </label>
                <button class="btn-osu-big btn-osu-big--rounded-small" type="submit" name="status" value="approved">
                    <i class="fas fa-lock-open"></i>Unlock
                </button>
                <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" type="submit" name="status" value="liveplay_required">
                    <i class="fas fa-video"></i>Require liveplay
                </button>
                <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary tomyum-panel__danger-text" type="submit" name="status" value="revoked">
                    <i class="fas fa-lock"></i>Revoke
                </button>
            </form>
        </div>

        <div class="tomyum-panel__card">
            <h2><i class="fas fa-handshake"></i>Approved Partner Clients</h2>
            <p class="tomyum-panel__hint">
                Third-party osu!lazer forks approved by Somtum staff. Add each official release's <code>osu.Game.dll</code> MD5 (32-hex <code>version_hash</code>) and optional <code>osu.Game.Rulesets.Osu.dll</code> SHA-256.
                When <b>Guarded bypass</b> is enabled for a partner, players running the server-streamed signed Partner Guard + matching hashes can play official modes (<code>0..3</code>) without manual Bootloader Unlock.
            </p>
            @if (session('partner_release_preview') && !empty(session('partner_release_preview')['ok']))
                @php
                    $rel = session('partner_release_preview');
                    $relVer = implode(', ', $rel['version_hashes'] ?? []);
                    $relRuleset = implode(', ', $rel['ruleset_hashes'] ?? []);
                    $relAllowedUsers = (string) ($rel['allowed_users'] ?? '');
                @endphp
                <div style="margin: 10px 0; padding: 12px; border-radius: 8px; background: rgba(120, 180, 255, 0.08); border: 1px solid rgba(120, 180, 255, 0.25)">
                    <div class="tomyum-panel__row" style="justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap">
                        <div>
                            <b>Build Inspection Preview:</b>
                            @if (($rel['url'] ?? '#') !== '#')
                                <a href="{{ $rel['url'] }}" target="_blank" rel="noopener">{{ $rel['repo'] ?? '' }} {{ $rel['tag'] ?? '' }}</a>
                            @else
                                <span>{{ $rel['repo'] ?? '' }} &middot; {{ $rel['tag'] ?? '' }}</span>
                            @endif
                            @if (($rel['lock_status'] ?? '') === 'ok')
                                <span class="tomyum-panel__pill">3rd-party lock OK</span>
                            @elseif (($rel['lock_status'] ?? '') === 'warn')
                                <span class="tomyum-panel__pill tomyum-panel__pill--bad">LOCK WARNING</span>
                            @endif
                        </div>
                        <div class="tomyum-panel__row" style="gap: 8px; flex-wrap: wrap">
                            <form method="POST" action="{{ route('panel.admin.client-unlocks.clients') }}" class="tomyum-panel__row" style="gap: 6px; align-items: center">
                                @csrf
                                <input type="hidden" name="action" value="add_dev_build">
                                <input type="hidden" name="slug" value="{{ $rel['slug'] ?? '' }}">
                                <input type="hidden" name="label" value="{{ $rel['tag'] ?? 'Private dev build' }}">
                                <input type="hidden" name="version_hash" value="{{ $relVer }}">
                                <input type="hidden" name="ruleset_hash" value="{{ $relRuleset }}">
                                <input class="input-text" type="text" name="allowed_users" value="{{ $relAllowedUsers }}" placeholder="Dev user(s), e.g. xtillius" style="width: 190px">
                                <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" type="submit">
                                    <i class="fas fa-flask"></i>Whitelist as dev build
                                </button>
                            </form>
                            <form method="POST" action="{{ route('panel.admin.client-unlocks.clients') }}">
                                @csrf
                                <input type="hidden" name="action" value="approve_release">
                                <input type="hidden" name="slug" value="{{ $rel['slug'] ?? '' }}">
                                <input type="hidden" name="release_tag" value="{{ $rel['tag'] ?? '' }}">
                                <input type="hidden" name="add_version_hashes" value="{{ $relVer }}">
                                <input type="hidden" name="add_ruleset_hashes" value="{{ $relRuleset }}">
                                <button class="btn-osu-big btn-osu-big--rounded-small" type="submit">
                                    <i class="fas fa-check"></i>Approve globally
                                </button>
                            </form>
                        </div>
                    </div>
                    <p class="tomyum-panel__hint" style="margin-top: 6px">{{ $rel['lock_detail'] ?? '' }}</p>
                    @foreach (($rel['notes'] ?? []) as $n)
                        <div class="tomyum-panel__hint">&bull; {{ $n }}</div>
                    @endforeach
                </div>
            @endif
            @if (count($approvedClients) === 0)
                <p class="tomyum-panel__empty">No third-party clients approved yet (TumThai only).</p>
            @else
                @foreach ($approvedClients as $client)
                    @php
                        $clientHashes = implode(', ', $client['version_hashes'] ?? []);
                        $rulesetHashes = implode(', ', $client['ruleset_hashes'] ?? []);
                        $githubRepo = (string) ($client['github_repo'] ?? '');
                        $guardedBypass = !empty($client['bypass_unlock_when_guarded']);
                        $trackReleases = !empty($client['track_releases']);
                        $autoApprove = !empty($client['auto_approve_releases']);
                        $devBuilds = is_array($client['dev_builds'] ?? null) ? $client['dev_builds'] : [];
                        $trustedDevIds = array_values(array_filter(array_map('intval', (array) ($client['trusted_dev_user_ids'] ?? [])), fn ($id) => $id > 0));
                        $trustedDevInput = implode(', ', array_map(fn ($id) => $devUsernames[$id] ?? (string) $id, $trustedDevIds));
                        $trustedDevBadges = array_map(fn ($id) => ($devUsernames[$id] ?? 'User #'.$id)." (#{$id})", $trustedDevIds);
                        $pendingRel = is_array($client['pending_release'] ?? null) ? $client['pending_release'] : null;
                    @endphp
                    <div style="padding: 10px 0; border-bottom: 1px solid rgba(255,255,255,0.06)">
                        <div class="tomyum-panel__row" style="justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap">
                            <div>
                                <b>{{ $client['name'] }}</b> <code>{{ $client['slug'] }}</code>
                                @if (!empty($client['enabled']))
                                    <span class="tomyum-panel__pill">enabled</span>
                                @else
                                    <span class="tomyum-panel__pill tomyum-panel__pill--bad">disabled</span>
                                @endif
                                @if ($guardedBypass)
                                    <span class="tomyum-panel__pill">guarded bypass ON</span>
                                @else
                                    <span class="tomyum-panel__badge">unlock required</span>
                                @endif
                                @if ($trackReleases)
                                    <span class="tomyum-panel__pill">{{ $autoApprove ? 'auto-whitelist ON' : 'release tracker ON' }}</span>
                                @endif
                                @if ($trustedDevIds !== [])
                                    <span class="tomyum-panel__pill">trusted dev auto-whitelist ({{ count($trustedDevIds) }})</span>
                                @endif
                                <span class="tomyum-panel__hint">&middot; {{ count($client['version_hashes'] ?? []) }} release / {{ count($devBuilds) }} dev hash(es)</span>
                                @if (!empty($client['last_approved_tag']))
                                    <span class="tomyum-panel__hint">&middot; Latest approved: <code>{{ $client['last_approved_tag'] }}</code></span>
                                @endif
                                @if (!empty($client['note']))
                                    <span class="tomyum-panel__hint">&middot; {{ $client['note'] }}</span>
                                @endif
                            </div>
                            <div class="tomyum-panel__row" style="gap: 6px; flex-wrap: wrap">
                                <form method="POST" action="{{ route('panel.admin.client-unlocks.clients') }}">
                                    @csrf
                                    <input type="hidden" name="action" value="toggle_guarded_bypass">
                                    <input type="hidden" name="slug" value="{{ $client['slug'] }}">
                                    <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" type="submit">
                                        {{ $guardedBypass ? 'Require unlock' : 'Enable guarded bypass' }}
                                    </button>
                                </form>
                                @if ($githubRepo !== '')
                                    <form method="POST" action="{{ route('panel.admin.client-unlocks.clients') }}">
                                        @csrf
                                        <input type="hidden" name="action" value="toggle_track_releases">
                                        <input type="hidden" name="slug" value="{{ $client['slug'] }}">
                                        <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" type="submit">
                                            {{ $trackReleases ? 'Stop tracking' : 'Track GitHub releases' }}
                                        </button>
                                    </form>
                                    <form method="POST" action="{{ route('panel.admin.client-unlocks.clients') }}">
                                        @csrf
                                        <input type="hidden" name="action" value="toggle_auto_approve">
                                        <input type="hidden" name="slug" value="{{ $client['slug'] }}">
                                        <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" type="submit">
                                            {{ $autoApprove ? 'Disable auto-whitelist' : 'Auto-whitelist verified' }}
                                        </button>
                                    </form>
                                    <form method="POST" action="{{ route('panel.admin.client-unlocks.clients') }}">
                                        @csrf
                                        <input type="hidden" name="action" value="check_release">
                                        <input type="hidden" name="slug" value="{{ $client['slug'] }}">
                                        <input type="hidden" name="github_repo" value="{{ $githubRepo }}">
                                        <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" type="submit">
                                            <i class="fas fa-sync-alt"></i>Check GitHub release
                                        </button>
                                    </form>
                                @endif
                                <form method="POST" action="{{ route('panel.admin.client-unlocks.clients') }}">
                                    @csrf
                                    <input type="hidden" name="action" value="toggle">
                                    <input type="hidden" name="slug" value="{{ $client['slug'] }}">
                                    <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" type="submit">
                                        {{ !empty($client['enabled']) ? 'Disable' : 'Enable' }}
                                    </button>
                                </form>
                                <form method="POST" action="{{ route('panel.admin.client-unlocks.clients') }}" onsubmit="return confirm('Remove partner client {{ $client['name'] }}?')">
                                    @csrf
                                    <input type="hidden" name="action" value="remove">
                                    <input type="hidden" name="slug" value="{{ $client['slug'] }}">
                                    <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary tomyum-panel__danger-text" type="submit">Remove</button>
                                </form>
                            </div>
                        </div>
                        <form method="POST" action="{{ route('panel.admin.client-unlocks.clients') }}" class="tomyum-panel__row" style="margin-top: 8px; align-items: flex-end; flex-wrap: wrap; gap: 8px">
                            @csrf
                            <input type="hidden" name="action" value="update_hashes">
                            <input type="hidden" name="slug" value="{{ $client['slug'] }}">
                            <label class="input-container tomyum-panel__field" style="flex: 2 1 300px">
                                <span class="input-container__label">Allowed osu.Game.dll MD5 version_hashes (comma-separated 32-hex)</span>
                                <input class="input-text" type="text" name="version_hashes" value="{{ $clientHashes }}" placeholder="e.g. 0123456789abcdef0123456789abcdef">
                            </label>
                            <label class="input-container tomyum-panel__field" style="flex: 2 1 300px">
                                <span class="input-container__label">Pinned osu.Game.Rulesets.Osu.dll SHA-256 (optional, 64-hex)</span>
                                <input class="input-text" type="text" name="ruleset_hashes" value="{{ $rulesetHashes }}" placeholder="64-hex SHA-256s, comma-separated">
                            </label>
                            <label class="input-container tomyum-panel__field" style="flex: 1 1 180px">
                                <span class="input-container__label">GitHub repo (owner/repo)</span>
                                <input class="input-text" type="text" name="github_repo" value="{{ $githubRepo }}" placeholder="e.g. morasooma/mosu">
                            </label>
                            <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" type="submit">
                                <i class="fas fa-save"></i>Save hashes
                            </button>
                        </form>

                        @if ($pendingRel !== null)
                            <div style="margin-top: 8px; padding: 10px; border-radius: 6px; background: rgba(255, 190, 80, 0.1); border: 1px solid rgba(255, 190, 80, 0.3)">
                                <div class="tomyum-panel__row" style="justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap">
                                    <div>
                                        <b>New GitHub release detected:</b>
                                        <a href="{{ $pendingRel['url'] ?? '#' }}" target="_blank" rel="noopener">{{ $pendingRel['repo'] ?? '' }} {{ $pendingRel['tag'] ?? '' }}</a>
                                        @if (($pendingRel['lock_status'] ?? '') === 'ok')
                                            <span class="tomyum-panel__pill">3rd-party lock OK</span>
                                        @else
                                            <span class="tomyum-panel__pill tomyum-panel__pill--bad">{{ strtoupper((string) ($pendingRel['lock_status'] ?? 'check')) }}</span>
                                        @endif
                                        <span class="tomyum-panel__hint">&middot; {{ count($pendingRel['version_hashes'] ?? []) }} version / {{ count($pendingRel['ruleset_hashes'] ?? []) }} ruleset hash(es)</span>
                                    </div>
                                    <form method="POST" action="{{ route('panel.admin.client-unlocks.clients') }}">
                                        @csrf
                                        <input type="hidden" name="action" value="approve_release">
                                        <input type="hidden" name="slug" value="{{ $client['slug'] }}">
                                        <input type="hidden" name="release_tag" value="{{ $pendingRel['tag'] ?? '' }}">
                                        <input type="hidden" name="add_version_hashes" value="{{ implode(', ', $pendingRel['version_hashes'] ?? []) }}">
                                        <input type="hidden" name="add_ruleset_hashes" value="{{ implode(', ', $pendingRel['ruleset_hashes'] ?? []) }}">
                                        <button class="btn-osu-big btn-osu-big--rounded-small" type="submit">
                                            <i class="fas fa-check"></i>Approve {{ $pendingRel['tag'] ?? '' }}
                                        </button>
                                    </form>
                                </div>
                            </div>
                        @endif

                        <div style="margin-top: 10px; padding: 10px; border-radius: 6px; background: rgba(255,255,255,0.03)">
                            <div class="tomyum-panel__hint" style="margin-bottom: 6px">
                                <b><i class="fas fa-flask"></i> Private / Unpublished Developer Builds ({{ count($devBuilds) }})</b>
                                &mdash; Whitelist a partner developer's local/branch build before it has a GitHub release (scoped to specific developer/tester usernames or user IDs, or leave users blank for all).
                            </div>

                            <form method="POST" action="{{ route('panel.admin.client-unlocks.clients') }}" class="tomyum-panel__row" style="margin-bottom: 10px; padding-bottom: 10px; border-bottom: 1px solid rgba(255,255,255,0.06); align-items: flex-end; flex-wrap: wrap; gap: 8px">
                                @csrf
                                <input type="hidden" name="action" value="update_trusted_devs">
                                <input type="hidden" name="slug" value="{{ $client['slug'] }}">
                                <label class="input-container tomyum-panel__field" style="flex: 2 1 320px">
                                    <span class="input-container__label">
                                        Auto-whitelist online dev builds for trusted developer accounts (usernames or user IDs, comma-separated; blank = disabled)
                                    </span>
                                    <input class="input-text" type="text" name="trusted_devs" value="{{ $trustedDevInput }}" placeholder="e.g. xtillius, 545">
                                </label>
                                <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" type="submit">
                                    <i class="fas fa-user-check"></i>Save trusted devs
                                </button>
                                @if ($trustedDevBadges !== [])
                                    <span class="tomyum-panel__hint" style="padding-bottom: 6px">
                                        Active after verification. New builds are private unless marked as shared.
                                        @foreach ($trustedDevBadges as $index => $badge)
                                            <span class="tomyum-panel__pill">{{ $badge }}{{ in_array($trustedDevIds[$index], \App\Libraries\TomYumMorasoomaBuilds::approvers($client), true) ? ' · shares verified builds' : '' }}</span>
                                        @endforeach
                                    </span>
                                @endif
                            </form>
                            @foreach ($devBuilds as $dev)
                                @php
                                    $devAllowedIds = array_map('intval', (array) ($dev['allowed_user_ids'] ?? []));
                                    $devAllowedLabels = array_map(fn ($id) => ($devUsernames[$id] ?? 'User #'.$id)." (#{$id})", $devAllowedIds);
                                @endphp
                                <div class="tomyum-panel__row" style="justify-content: space-between; align-items: center; gap: 8px; padding: 4px 0; flex-wrap: wrap">
                                    <div class="tomyum-panel__hint">
                                        <b>{{ $dev['label'] ?? 'Dev build' }}</b>
                                        &middot; MD5 <code>{{ $dev['version_hash'] ?? '' }}</code>
                                        @if (!empty($dev['ruleset_hash']))
                                            &middot; Ruleset SHA <code>{{ substr((string) $dev['ruleset_hash'], 0, 16) }}…</code>
                                        @endif
                                        &middot; Allowed:
                                        @if ($devAllowedLabels === [])
                                            <span class="tomyum-panel__badge">{{ isset($dev['shared_by']) ? 'Verified players · shared by #'.$dev['shared_by'] : 'anyone' }}</span>
                                        @else
                                            <span class="tomyum-panel__pill">{{ implode(', ', $devAllowedLabels) }}</span>
                                        @endif
                                    </div>
                                    <form method="POST" action="{{ route('panel.admin.client-unlocks.clients') }}">
                                        @csrf
                                        <input type="hidden" name="action" value="remove_dev_build">
                                        <input type="hidden" name="slug" value="{{ $client['slug'] }}">
                                        <input type="hidden" name="version_hash" value="{{ $dev['version_hash'] ?? '' }}">
                                        <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary tomyum-panel__danger-text" type="submit">Remove</button>
                                    </form>
                                </div>
                            @endforeach

                            <form method="POST" action="{{ route('panel.admin.client-unlocks.clients') }}" class="tomyum-panel__row" style="margin-top: 8px; align-items: flex-end; flex-wrap: wrap; gap: 8px">
                                @csrf
                                <input type="hidden" name="action" value="add_dev_build">
                                <input type="hidden" name="slug" value="{{ $client['slug'] }}">
                                <label class="input-container tomyum-panel__field" style="flex: 1 1 150px">
                                    <span class="input-container__label">Build label</span>
                                    <input class="input-text" type="text" name="label" placeholder="e.g. mosu PR #10 dev">
                                </label>
                                <label class="input-container tomyum-panel__field" style="flex: 2 1 230px">
                                    <span class="input-container__label">osu.Game.dll MD5 (32-hex)</span>
                                    <input class="input-text" type="text" name="version_hash" placeholder="32-hex MD5 from Partner Guard or md5sum" required>
                                </label>
                                <label class="input-container tomyum-panel__field" style="flex: 2 1 230px">
                                    <span class="input-container__label">osu.Game.Rulesets.Osu.dll SHA-256 (64-hex, optional)</span>
                                    <input class="input-text" type="text" name="ruleset_hash" placeholder="64-hex SHA-256">
                                </label>
                                <label class="input-container tomyum-panel__field" style="flex: 1 1 180px">
                                    <span class="input-container__label">Allowed dev user(s)</span>
                                    <input class="input-text" type="text" name="allowed_users" placeholder="e.g. xtillius, blueskychan_">
                                </label>
                                <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" type="submit">
                                    <i class="fas fa-plus"></i>Whitelist private build
                                </button>
                            </form>

                            <form method="POST" action="{{ route('panel.admin.client-unlocks.clients') }}" enctype="multipart/form-data" class="tomyum-panel__row" style="margin-top: 8px; align-items: flex-end; flex-wrap: wrap; gap: 8px">
                                @csrf
                                <input type="hidden" name="action" value="inspect_upload">
                                <input type="hidden" name="slug" value="{{ $client['slug'] }}">
                                <label class="input-container tomyum-panel__field" style="flex: 2 1 260px">
                                    <span class="input-container__label">Or upload unpublished .zip / *-full.nupkg / osu.Game.dll (+ osu.Game.Rulesets.Osu.dll)</span>
                                    <input class="input-text" type="file" name="build_files[]" multiple accept=".zip,.nupkg,.dll" required>
                                </label>
                                <label class="input-container tomyum-panel__field" style="flex: 1 1 150px">
                                    <span class="input-container__label">Build label</span>
                                    <input class="input-text" type="text" name="build_label" placeholder="private-dev">
                                </label>
                                <label class="input-container tomyum-panel__field" style="flex: 1 1 160px">
                                    <span class="input-container__label">Dev user(s) (optional)</span>
                                    <input class="input-text" type="text" name="allowed_users" placeholder="e.g. xtillius">
                                </label>
                                <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" type="submit">
                                    <i class="fas fa-search"></i>Inspect archive / DLLs
                                </button>
                            </form>
                        </div>
                    </div>
                @endforeach
            @endif

            <form method="POST" action="{{ route('panel.admin.client-unlocks.clients') }}" class="tomyum-panel__row" style="margin-top: 12px; align-items: flex-end; flex-wrap: wrap">
                @csrf
                <input type="hidden" name="action" value="add">
                <label class="input-container tomyum-panel__field">
                    <span class="input-container__label">Client name</span>
                    <input class="input-text" type="text" name="name" placeholder="Morasooma" maxlength="64" required>
                </label>
                <label class="input-container tomyum-panel__field">
                    <span class="input-container__label">Slug</span>
                    <input class="input-text" type="text" name="slug" placeholder="morasooma" maxlength="32" required>
                </label>
                <label class="input-container tomyum-panel__field" style="flex: 2 1 240px">
                    <span class="input-container__label">osu.Game.dll MD5 version_hashes (optional)</span>
                    <input class="input-text" type="text" name="version_hashes" placeholder="32-hex MD5s, comma-separated">
                </label>
                <label class="input-container tomyum-panel__field" style="flex: 1 1 180px">
                    <span class="input-container__label">GitHub repo (optional)</span>
                    <input class="input-text" type="text" name="github_repo" placeholder="morasooma/mosu">
                </label>
                <label class="input-container tomyum-panel__field" style="flex: 1 1 180px">
                    <span class="input-container__label">Notes / limitations</span>
                    <input class="input-text" type="text" name="note" maxlength="200">
                </label>
                <label class="tomyum-panel__field"><input type="checkbox" name="enabled" value="1" checked> Enabled</label>
                <label class="tomyum-panel__field"><input type="checkbox" name="bypass_unlock_when_guarded" value="1"> Guarded bypass</label>
                <div><button class="btn-osu-big btn-osu-big--rounded-thin" type="submit"><i class="fas fa-plus"></i> Add partner client</button></div>
            </form>
        </div>

        <div class="tomyum-panel__card">
            <h2><i class="fas fa-satellite-dish"></i>Recent Partner Guard Sessions (Live &amp; Unpublished Build Detector)</h2>
            <p class="tomyum-panel__hint">
                Whenever a developer or player signs into Somtum from a Partner Client (such as an unpublished <code>morasooma/mosu</code> dev branch), the server-streamed Partner Guard measures <code>osu.Game.dll</code> MD5 + <code>osu.Game.Rulesets.Osu.dll</code> SHA-256 in RAM and lists the session here for 48 hours so you can whitelist their build in 1 click without needing a GitHub release.
            </p>
            @if (empty($partnerSessions))
                <p class="tomyum-panel__empty">No recent Partner Client sessions seen in the last 48 hours.</p>
            @else
                <div style="overflow-x: auto">
                    <table class="tomyum-panel__table" style="width: 100%">
                        <thead>
                            <tr>
                                <th>Player</th>
                                <th>Partner / Client</th>
                                <th>Guard</th>
                                <th>Measured Hashes (RAM)</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($partnerSessions as $ps)
                                <tr>
                                    <td>
                                        <a href="{{ route('panel.admin.users.show', ['user' => $ps['user_id']]) }}"><b>{{ $ps['username'] }}</b></a>
                                        <span class="tomyum-panel__muted">#{{ $ps['user_id'] }}</span>
                                    </td>
                                    <td>
                                        <b>{{ $ps['client_label'] }}</b><br>
                                        <span class="tomyum-panel__hint"><code>{{ $ps['partner'] }}</code> &middot; {{ $ps['platform'] }}</span>
                                    </td>
                                    <td>
                                        @if ($ps['guard'] === 'verified')
                                            <span class="tomyum-panel__pill">verified</span>
                                        @elseif ($ps['guard'] === 'flagged')
                                            <span class="tomyum-panel__pill tomyum-panel__pill--bad">flagged (0x{{ dechex($ps['findings']) }})</span>
                                        @else
                                            <span class="tomyum-panel__badge">{{ $ps['guard'] }}</span>
                                        @endif
                                        <div class="tomyum-panel__hint">{{ $ps['build_id'] }}</div>
                                    </td>
                                    <td style="font-size: 12px">
                                        <div>MD5: <code>{{ $ps['game_md5'] ?: '—' }}</code></div>
                                        @if (!empty($ps['osu_r_sha']))
                                            <div>Ruleset: <code>{{ substr($ps['osu_r_sha'], 0, 24) }}…</code></div>
                                        @endif
                                    </td>
                                    <td>
                                        @if ($ps['whitelist_state'] === 'global')
                                            <span class="tomyum-panel__pill">whitelisted (release)</span>
                                        @elseif ($ps['whitelist_state'] === 'dev')
                                            <span class="tomyum-panel__pill">whitelisted (dev)</span>
                                        @else
                                            <span class="tomyum-panel__pill tomyum-panel__pill--bad">not whitelisted</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if (!empty($ps['game_md5']) && $ps['whitelist_state'] === 'unwhitelisted' && $ps['guard'] !== 'flagged')
                                            <div class="tomyum-panel__row" style="gap: 6px; flex-wrap: wrap">
                                                <form method="POST" action="{{ route('panel.admin.client-unlocks.clients') }}">
                                                    @csrf
                                                    <input type="hidden" name="action" value="add_dev_build">
                                                    <input type="hidden" name="slug" value="{{ $ps['partner'] }}">
                                                    <input type="hidden" name="label" value="{{ $ps['username'] }} ({{ $ps['client_label'] }} {{ $ps['platform'] }})">
                                                    <input type="hidden" name="version_hash" value="{{ $ps['game_md5'] }}">
                                                    <input type="hidden" name="ruleset_hash" value="{{ $ps['osu_r_sha'] }}">
                                                    <input type="hidden" name="allowed_users" value="{{ $ps['user_id'] }}">
                                                    <button class="btn-osu-big btn-osu-big--rounded-small" type="submit">
                                                        <i class="fas fa-user-check"></i>Whitelist for {{ $ps['username'] }}
                                                    </button>
                                                </form>
                                                <form method="POST" action="{{ route('panel.admin.client-unlocks.clients') }}">
                                                    @csrf
                                                    <input type="hidden" name="action" value="approve_release">
                                                    <input type="hidden" name="slug" value="{{ $ps['partner'] }}">
                                                    <input type="hidden" name="release_tag" value="{{ $ps['client_label'] }}">
                                                    <input type="hidden" name="add_version_hashes" value="{{ $ps['game_md5'] }}">
                                                    <input type="hidden" name="add_ruleset_hashes" value="{{ $ps['osu_r_sha'] }}">
                                                    <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" type="submit">
                                                        Global
                                                    </button>
                                                </form>
                                            </div>
                                        @else
                                            <span class="tomyum-panel__hint">—</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        @if (count($rows) === 0)
            <div class="tomyum-panel__card">
                <p class="tomyum-panel__empty">No client unlock requests in this tab.</p>
            </div>
        @endif

        @foreach ($rows as $row)
            @php
                $osu = $row->connections['osu_bancho'] ?? ['linked' => false];
                $discord = $row->connections['discord'] ?? ['linked' => false];
            @endphp
            <div class="tomyum-panel__card">
                <div class="tomyum-panel__card-head">
                    <h2>
                        <a href="{{ route('panel.admin.users.show', ['user' => $row->user_id]) }}">{{ $row->username ?? 'User #'.$row->user_id }}</a>
                        <span class="tomyum-panel__muted">#{{ $row->user_id }}</span>
                        &middot;
                        <span class="tomyum-panel__badge">{{ $row->client_name }}</span>
                        <span class="tomyum-panel__badge">{{ App\Libraries\TomYumClientUnlock::scopeLabel($row->client_scope ?? 'lazer') }}</span>
                        @if ($row->status === 'approved')
                            <span class="tomyum-panel__pill">unlocked</span>
                        @elseif ($row->status === 'pending')
                            <span class="tomyum-panel__badge">PENDING</span>
                        @else
                            <span class="tomyum-panel__pill tomyum-panel__pill--bad">{{ App\Libraries\TomYumClientUnlock::STATUSES[$row->status] ?? $row->status }}</span>
                        @endif
                    </h2>
                    <div class="tomyum-panel__row" style="gap: 8px">
                        <a class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" href="{{ route('users.show', ['user' => $row->user_id]) }}">
                            <i class="fas fa-user"></i>Profile
                        </a>
                        <a class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" href="{{ route('panel.admin.users.show', ['user' => $row->user_id]) }}">
                            <i class="fas fa-user-shield"></i>Admin account
                        </a>
                    </div>
                </div>

                <p class="tomyum-panel__hint">
                    @if (!empty($row->whitelisted))
                        <span class="tomyum-panel__pill">Server whitelisted</span> &middot;
                    @endif
                    <b>osu.ppy.sh:</b>
                    @if (!empty($osu['linked']))
                        <a href="https://osu.ppy.sh/users/{{ $osu['id'] }}" target="_blank" rel="nofollow noopener">{{ $osu['name'] ?? $osu['id'] }}</a>
                        @if (isset($osu['age_months']) && is_int($osu['age_months']))
                            <span>({{ $osu['age_months'] }}m old)</span>
                        @endif
                        @if (!empty($osu['restricted']) || !empty($osu['restricted_recently']))
                            <span style="color: hsl(var(--hsl-red-1))">(restricted!)</span>
                        @elseif (isset($osu['age_months']) && is_int($osu['age_months']) && $osu['age_months'] < App\Libraries\TomYumClientUnlock::MIN_OSU_ACCOUNT_MONTHS)
                            <span style="color: hsl(var(--hsl-orange-1))">(&lt; {{ App\Libraries\TomYumClientUnlock::MIN_OSU_ACCOUNT_MONTHS }}m old)</span>
                        @endif
                    @else
                        <span style="color: hsl(var(--hsl-red-1))">unlinked</span>
                    @endif
                    &middot;
                    <b>Discord:</b>
                    @if (!empty($discord['linked']))
                        {{ $discord['name'] ?? $discord['id'] }}
                    @else
                        <span style="color: hsl(var(--hsl-red-1))">unlinked</span>
                    @endif
                    &middot;
                    Updated {{ $row->updated_at }} UTC
                    @if (!empty($row->reviewer_username))
                        &middot; Last reviewed by {{ $row->reviewer_username }}
                    @endif
                </p>

                @if (!empty($row->reason))
                    <p><b>Player note:</b> {{ $row->reason }}</p>
                @endif

                <form method="POST" action="{{ route('panel.admin.client-unlocks.update', ['user' => $row->user_id]) }}" class="tomyum-panel__row" style="margin-top: 10px; align-items: flex-end; flex-wrap: wrap; gap: 10px">
                    @csrf
                    <input type="hidden" name="return_filter" value="{{ $filter }}">
                    <label class="input-container tomyum-panel__field" style="flex: 0 1 180px">
                        <span class="input-container__label">Client target</span>
                        <select class="input-text" name="client_scope">
                            @php $rowScope = App\Libraries\TomYumClientUnlock::normalizeScope($row->client_scope ?? 'lazer'); @endphp
                            @foreach (App\Libraries\TomYumClientUnlock::SCOPES as $scopeKey => $scopeLabel)
                                <option value="{{ $scopeKey }}" @selected($rowScope === $scopeKey)>{{ $scopeLabel }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="input-container tomyum-panel__field" style="flex: 1 1 280px">
                        <span class="input-container__label">Staff note</span>
                        <input class="input-text" type="text" name="staff_note" value="{{ $row->staff_note ?? '' }}" placeholder="Optional note / liveplay reason…" maxlength="1500">
                    </label>
                    <button class="btn-osu-big btn-osu-big--rounded-small" type="submit" name="status" value="approved">
                        <i class="fas fa-check"></i>Approve unlock
                    </button>
                    <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary" type="submit" name="status" value="liveplay_required">
                        <i class="fas fa-video"></i>Require liveplay
                    </button>
                    <button class="btn-osu-big btn-osu-big--rounded-small btn-osu-big--panel-secondary tomyum-panel__danger-text" type="submit" name="status" value="revoked">
                        <i class="fas fa-lock"></i>Revoke / Reject
                    </button>
                </form>
            </div>
        @endforeach
    </div>
@endsection
