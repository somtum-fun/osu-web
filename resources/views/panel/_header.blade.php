{{--
    Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
    See the LICENCE file in the repository root for full licence text.
--}}
{{--
    TomYum staff panels: osu-web's page header with the panel's pages as tabs (like the rankings'),
    the other panels next to the title, the way back from a deeper page, and the last action's
    message. Styles: bem/tomyum-panel.less.
--}}
@php
    use App\Http\Controllers\Panel\Controller as PanelController;

    $routeName = Route::currentRouteName() ?? '';
    $user = Auth::user();

    $canBn = PanelController::canUseBn($user);
    $canGmt = PanelController::canUseGmt($user);
    $canTc = PanelController::canUseTc($user);
    $canAdmin = PanelController::canUseAdmin($user);

    $linkItem = static fn (string $title, string $route, array $prefixes, ?bool $allowed = null): array => [
        'type' => 'link',
        'title' => $title,
        'route' => $route,
        'prefixes' => $prefixes,
        'allowed' => $allowed,
    ];

    $groupItem = static fn (string $key, string $title, array $children, ?bool $allowed = null): array => [
        'type' => 'group',
        'key' => $key,
        'title' => $title,
        'children' => $children,
        'allowed' => $allowed,
    ];

    // [title, route, allowed, navigation items]
    $panels = [
        'bn' => ['BN', 'panel.bn.index', $canBn, [
            $linkItem('Import & upload', 'panel.bn.index', ['panel.bn.index', 'panel.bn.job', 'panel.bn.import']),
            $linkItem('Manage sets', 'panel.bn.sets.index', ['panel.bn.sets.']),
        ]],
        'gmt' => ['GMT', 'panel.gmt.index', $canGmt, [
            $linkItem('Overview', 'panel.gmt.index', ['panel.gmt.index', 'panel.gmt.users.']),
            $linkItem('Chat log', 'panel.gmt.chat', ['panel.gmt.chat']),
            $linkItem('Sign-ups', 'panel.gmt.registrations.index', ['panel.gmt.registrations.']),
            $linkItem('circleguard', 'panel.gmt.circleguard.index', ['panel.gmt.circleguard.']), // TomYum
            $linkItem('Held scores', 'panel.gmt.held.index', ['panel.gmt.held.']), // TomYum (and the impossible ones' evidence)
            $linkItem('Flag history', 'panel.gmt.flag-history', ['panel.gmt.flag-history']), // TomYum: history only
        ]],
        // The Tournament Committee: live matches, and the banners and badges pages (also the admin's).
        'tc' => ['TC', 'panel.tc.index', $canTc, [
            $linkItem('Matches', 'panel.tc.index', ['panel.tc.index', 'panel.tc.matches.']),
            $linkItem('Tournaments', 'panel.tc.tournaments.index', ['panel.tc.tournaments.']), // TomYum
            $linkItem('Banners', 'panel.tc.tournament-banners.index', ['panel.tc.tournament-banners.']),
            $linkItem('Badges', 'panel.tc.badges.index', ['panel.tc.badges.']),
            $linkItem('Assets', 'panel.tc.assets.index', ['panel.tc.assets.']),
        ]],
        'admin' => ['Admin', 'panel.admin.index', $canAdmin, [
            $linkItem('Overview', 'panel.admin.index', ['panel.admin.index', 'panel.admin.pp-rework', 'panel.admin.pp-library']),
            $linkItem('Accounts', 'panel.admin.users.index', ['panel.admin.users.']),
            $linkItem('Groups', 'panel.admin.groups.index', ['panel.admin.groups.']),
            $groupItem('gameplay', 'Gameplay', [
                $linkItem('Daily challenge', 'panel.admin.daily-challenge.index', ['panel.admin.daily-challenge.']),
                $linkItem('Ranked Play', 'panel.admin.matchmaking.index', ['panel.admin.matchmaking.']),
                $linkItem('Ranked mods', 'panel.admin.mods.index', ['panel.admin.mods.']),
                $linkItem('Custom rulesets', 'panel.admin.rulesets.index', ['panel.admin.rulesets.']), // TomYum
            ]),
            $groupItem('content', 'Content', [
                $linkItem('Tournaments', 'panel.admin.tournaments.index', ['panel.admin.tournaments.']), // TomYum
                $linkItem('News', 'panel.admin.news.index', ['panel.admin.news.']),
                $linkItem('Artists', 'panel.admin.artists.index', ['panel.admin.artists.']),
                $linkItem('Contests', 'panel.admin.contests.index', ['panel.admin.contests.']),
            ]),
            $groupItem('appearance', 'Appearance', [
                $linkItem('Badges', 'panel.admin.badges.index', ['panel.admin.badges.']),
                $linkItem('Assets', 'panel.admin.assets.index', ['panel.admin.assets.']),
                $linkItem('Titles', 'panel.admin.titles.index', ['panel.admin.titles.']),
                $linkItem('Banners', 'panel.admin.tournament-banners.index', ['panel.admin.tournament-banners.']),
                $linkItem('Backgrounds', 'panel.admin.seasonal-backgrounds.index', ['panel.admin.seasonal-backgrounds.']),
                $linkItem('Menu banners', 'panel.admin.menu-banners.index', ['panel.admin.menu-banners.']),
                $linkItem('Branding', 'panel.admin.branding.index', ['panel.admin.branding.']),
            ]),
            $groupItem('system', 'System', [
                $linkItem('Beatmap mirrors', 'panel.admin.beatmap-mirrors.index', ['panel.admin.beatmap-mirrors.']), // TomYum
                $linkItem('Anti-cheat', 'panel.admin.anticheat', ['panel.admin.anticheat', 'panel.admin.anticheat.findings', 'panel.admin.anticheat.scan-set', 'panel.admin.anticheat-killswitch']), // TomYum
                $linkItem('Replay provenance', 'panel.admin.anticheat.replays', ['panel.admin.anticheat.replays']), // TomYum
                $linkItem('Servers', 'panel.admin.servers', ['panel.admin.servers']), // TomYum
                $linkItem('Client errors', 'panel.admin.client-errors', ['panel.admin.client-errors']), // TomYum
                $linkItem('TumThai builds', 'panel.admin.tumthai-builds', ['panel.admin.tumthai-builds']), // TomYum
                $linkItem('Client unlocks', 'panel.admin.client-unlocks.index', ['panel.admin.client-unlocks.']), // TomYum
            ]),
            $linkItem('Staff log', 'panel.admin.log', ['panel.admin.log']),
        ]],
    ];

    $current = null;
    foreach (array_keys($panels) as $key) {
        if (str_starts_with($routeName, "panel.{$key}.")) {
            $current = $key;
        }
    }

    $matches = static fn (array $prefixes): bool => collect($prefixes)->contains(
        static fn (string $prefix): bool => str_ends_with($prefix, '.') ? str_starts_with($routeName, $prefix) : $routeName === $prefix,
    );

    $navItems = [];
    $activeNav = null;
    // The panels' front page has no tabs: its tiles are the panels (and the switch is by the title).
    if ($current !== null) {
        $panelAllowed = $panels[$current][2];

        foreach ($panels[$current][3] as $item) {
            if ($item['type'] === 'group') {
                $groupAllowed = $item['allowed'] ?? $panelAllowed;
                $children = [];
                $groupActive = false;

                foreach ($item['children'] as $child) {
                    if (!($child['allowed'] ?? $groupAllowed)) {
                        continue;
                    }

                    $childActive = $matches($child['prefixes']);
                    if ($childActive) {
                        $groupActive = true;
                        $activeNav = ['title' => $child['title'], 'group' => $item['title']];
                    }

                    $children[] = [
                        'title' => $child['title'],
                        'url' => route($child['route']),
                        'active' => $childActive,
                    ];
                }

                // Hide dropdown categories when the user has permission for none of their items.
                if (count($children) === 0) {
                    continue;
                }

                $navItems[] = [
                    'type' => 'group',
                    'key' => $item['key'],
                    'title' => $item['title'],
                    'active' => $groupActive,
                    'children' => $children,
                ];
            } else {
                if (!($item['allowed'] ?? $panelAllowed)) {
                    continue;
                }

                $active = $matches($item['prefixes']);
                if ($active) {
                    $activeNav = ['title' => $item['title'], 'group' => null];
                }

                $navItems[] = [
                    'type' => 'link',
                    'title' => $item['title'],
                    'url' => route($item['route']),
                    'active' => $active,
                ];
            }
        }

        if ($activeNav === null && count($navItems) > 0) {
            $first = $navItems[0];
            $activeNav = $first['type'] === 'group'
                ? ['title' => $first['children'][0]['title'], 'group' => $first['title']]
                : ['title' => $first['title'], 'group' => null];
        }
    }

    // A page below a tab (a player, a set, an import) says where it is.
    $deeper = array_slice($crumbs ?? [], 2);
    $status = session('panel_status');
    // TomYum: a newer TomYum release is out (the game server's update check), for administrators.
    $updateNotice = $canAdmin ? App\Libraries\TomYumUpdateNotice::current() : null;
@endphp
@component('layout._page_header_v4', ['params' => [
    'links' => null,
    'theme' => 'panel',
]])
    @slot('titleAppend')
        <div class="tomyum-panel-switch">
            @foreach ($panels as $key => [$title, $route, $allowed])
                @if ($allowed)
                    <a
                        class="{{ class_with_modifiers('tomyum-panel-switch__item', ['active' => $key === $current]) }}"
                        href="{{ route($route) }}"
                    >{{ $title }}</a>
                @endif
            @endforeach
        </div>
        {{-- One box for everything: a player, a beatmap or set, a score (PagesController::search). --}}
        <form class="tomyum-panel-search" action="{{ route('panel.search') }}" method="GET" role="search">
            <i class="fas fa-search tomyum-panel-search__icon"></i>
            <input class="tomyum-panel-search__input" type="search" name="q" placeholder="Player, beatmap or score link…" autocomplete="off" aria-label="Find a player, beatmap or score">
        </form>
        {{-- A page about one game mode (ranked mods): its mode icons after the search, not on top of it. --}}
        @isset($panelRuleset)
            <div class="tomyum-panel-ruleset hidden-xs">
                @include('objects._ruleset_selector', ['currentRuleset' => $panelRuleset['current'], 'urlFn' => $panelRuleset['urlFn']])
            </div>
        @endisset
    @endslot
@endcomponent
@if (count($navItems) > 0)
    <div class="header-v4 header-v4--panel tomyum-panel-nav-bar" data-panel-nav>
        <div class="header-v4__container">
            <div class="header-v4__content">
                <div class="header-v4__row header-v4__row--bar">
                    <nav class="tomyum-panel-nav" aria-label="{{ $panels[$current][0] }} panel navigation">
                        <ul class="header-nav-v4 header-nav-v4--list">
                            @foreach ($navItems as $item)
                                @if ($item['type'] === 'group')
                                    @php
                                        $menuId = "panel-nav-{$current}-{$item['key']}";
                                    @endphp
                                    <li class="header-nav-v4__item tomyum-panel-nav__item--dropdown" data-panel-nav-dropdown>
                                        <button
                                            type="button"
                                            class="{{ class_with_modifiers('header-nav-v4__link', ['active' => $item['active']]) }} tomyum-panel-nav__toggle js-click-menu"
                                            data-click-menu-target="{{ $menuId }}"
                                            data-panel-nav-toggle
                                            aria-haspopup="menu"
                                            aria-expanded="false"
                                            aria-controls="{{ $menuId }}"
                                        >
                                            <span class="fake-bold" data-content="{{ $item['title'] }}">{{ $item['title'] }}</span>
                                            <span class="fas fa-chevron-down tomyum-panel-nav__chevron" aria-hidden="true"></span>
                                        </button>
                                        <div
                                            id="{{ $menuId }}"
                                            class="simple-menu tomyum-panel-nav__menu js-click-menu"
                                            data-click-menu-id="{{ $menuId }}"
                                            data-panel-nav-menu
                                            data-visibility="hidden"
                                            role="menu"
                                            aria-label="{{ $item['title'] }}"
                                        >
                                            @foreach ($item['children'] as $child)
                                                <a
                                                    class="{{ class_with_modifiers('simple-menu__item', ['active' => $child['active']]) }} js-click-menu--close"
                                                    href="{{ $child['url'] }}"
                                                    role="menuitem"
                                                    @if ($child['active']) aria-current="page" @endif
                                                >
                                                    {{ $child['title'] }}
                                                </a>
                                            @endforeach
                                        </div>
                                    </li>
                                @else
                                    <li class="header-nav-v4__item">
                                        <a
                                            class="{{ class_with_modifiers('header-nav-v4__link', ['active' => $item['active']]) }}"
                                            href="{{ $item['url'] }}"
                                            @if ($item['active']) aria-current="page" @endif
                                        >
                                            <span class="fake-bold" data-content="{{ $item['title'] }}">{{ $item['title'] }}</span>
                                        </a>
                                    </li>
                                @endif
                            @endforeach
                        </ul>

                        <div class="header-nav-mobile" data-panel-nav-mobile>
                            <button
                                type="button"
                                class="header-nav-mobile__toggle tomyum-panel-nav-mobile__toggle js-click-menu"
                                data-click-menu-target="header-nav-mobile"
                                data-panel-nav-mobile-toggle
                                aria-haspopup="true"
                                aria-expanded="false"
                                aria-controls="header-nav-mobile"
                            >
                                @if ($activeNav['group'] !== null)
                                    <span class="tomyum-panel-nav-mobile__parent">{{ $activeNav['group'] }} /</span>
                                @endif
                                {{ $activeNav['title'] }}
                                <span class="header-nav-mobile__toggle-icon">
                                    <span class="fas fa-chevron-down" aria-hidden="true"></span>
                                </span>
                            </button>

                            <ul
                                id="header-nav-mobile"
                                class="header-nav-mobile__menu tomyum-panel-nav-mobile__menu js-click-menu"
                                data-click-menu-id="header-nav-mobile"
                                data-panel-nav-mobile-menu
                                data-visibility="hidden"
                            >
                                @foreach ($navItems as $item)
                                    @if ($item['type'] === 'group')
                                        @php
                                            $mobileGroupId = "panel-nav-mobile-{$current}-{$item['key']}";
                                        @endphp
                                        <li class="tomyum-panel-nav-mobile__group">
                                            <button
                                                type="button"
                                                class="{{ class_with_modifiers('header-nav-mobile__item', ['active' => $item['active']]) }} tomyum-panel-nav-mobile__group-toggle"
                                                data-panel-nav-mobile-group
                                                aria-expanded="{{ $item['active'] ? 'true' : 'false' }}"
                                                aria-controls="{{ $mobileGroupId }}"
                                            >
                                                <span>{{ $item['title'] }}</span>
                                                <span class="fas fa-chevron-down tomyum-panel-nav-mobile__group-chevron" aria-hidden="true"></span>
                                            </button>
                                            <ul
                                                id="{{ $mobileGroupId }}"
                                                class="tomyum-panel-nav-mobile__children"
                                                @if (!$item['active']) hidden @endif
                                            >
                                                @foreach ($item['children'] as $child)
                                                    <li>
                                                        <a
                                                            class="{{ class_with_modifiers('header-nav-mobile__item', ['active' => $child['active']]) }} tomyum-panel-nav-mobile__child js-click-menu--close"
                                                            href="{{ $child['url'] }}"
                                                            @if ($child['active']) aria-current="page" @endif
                                                        >
                                                            {{ $child['title'] }}
                                                        </a>
                                                    </li>
                                                @endforeach
                                            </ul>
                                        </li>
                                    @else
                                        <li>
                                            <a
                                                class="{{ class_with_modifiers('header-nav-mobile__item', ['active' => $item['active']]) }} js-click-menu--close"
                                                href="{{ $item['url'] }}"
                                                @if ($item['active']) aria-current="page" @endif
                                            >
                                                {{ $item['title'] }}
                                            </a>
                                        </li>
                                    @endif
                                @endforeach
                            </ul>
                        </div>
                    </nav>

                    {{-- A page about one game mode (ranked mods) picks it like the rankings: osu-web's mode icons. --}}
                    @isset($panelRuleset)
                        <div class="visible-xs tomyum-panel-nav-mobile__ruleset">
                            @include('objects._ruleset_selector', ['currentRuleset' => $panelRuleset['current'], 'urlFn' => $panelRuleset['urlFn']])
                        </div>
                    @endisset
                </div>
            </div>
        </div>
    </div>
@endif
@if (count($deeper) > 0 || $status !== null || $updateNotice !== null)
    <div class="osu-page osu-page--admin tomyum-panel tomyum-panel--top">
        @if (count($deeper) > 0)
            <nav class="tomyum-panel__crumbs">
                @foreach ($crumbs as $index => $crumb)
                    @continue($index === 0)
                    @if (isset($crumb['url']) && !$loop->last)
                        <a href="{{ $crumb['url'] }}">{{ $crumb['title'] }}</a>
                        <i class="fas fa-chevron-right"></i>
                    @else
                        <span>{{ $crumb['title'] }}</span>
                    @endif
                @endforeach
            </nav>
        @endif
        @if ($updateNotice !== null)
            <div class="tomyum-panel__status tomyum-panel__status--{{ $updateNotice['security'] ? 'error' : 'update' }}">
                <span>
                    @if ($updateNotice['security'])
                        <strong>TomYum {{ $updateNotice['latest'] }} fixes a security problem.</strong>
                        This server runs {{ $updateNotice['current'] }}: update soon.
                    @else
                        TomYum {{ $updateNotice['latest'] }} is out. This server runs {{ $updateNotice['current'] }}.
                    @endif
                    <a href="{{ $updateNotice['url'] }}" target="_blank" rel="noopener noreferrer">What's new</a>
                </span>
            </div>
        @endif
        @if ($status !== null)
            <div class="tomyum-panel__status tomyum-panel__status--{{ $status['type'] }}">
                <span>
                    {{ $status['message'] }}
                    @if ($status['link'] ?? null)
                        &mdash; <a href="{{ $status['link']['url'] }}">{{ $status['link']['text'] }}</a>
                    @endif
                </span>
            </div>
        @endif
    </div>
@endif

{{--
    The panels' own "are you sure?" box, in place of the browser's prompt(): a button with
    data-panel-ask="Question" (and data-panel-field="note" for a text answer, data-panel-confirm="Remove",
    data-panel-danger) asks first; confirming fills its form's field and sends the form as that button.
--}}
<dialog class="tomyum-panel-dialog js-panel-dialog">
    <form method="dialog" class="tomyum-panel-dialog__box">
        <p class="tomyum-panel-dialog__question js-panel-dialog-question"></p>
        <label class="input-container js-panel-dialog-field-wrap">
            <span class="input-container__label js-panel-dialog-label">Reason</span>
            <input class="input-text js-panel-dialog-field" type="text" maxlength="500" autocomplete="off">
        </label>
        <div class="tomyum-panel-dialog__buttons">
            <button class="btn-osu-big btn-osu-big--rounded-thin btn-osu-big--panel-secondary" value="cancel" type="submit">Cancel</button>
            <button class="btn-osu-big btn-osu-big--rounded-thin js-panel-dialog-confirm" value="confirm" type="submit">OK</button>
        </div>
    </form>
</dialog>
<script>
    // On phones a table row is a card (tomyum-panel.less): each cell gets its column's heading as a label.
    // This script is above the page's tables, so on a fresh load it waits for them (else it found none, and
    // phones got the desktop tables); on a Turbo visit the page is already there.
    function tomyumLabelPanelTables() {
    document.querySelectorAll('.tomyum-panel__table:not(.tomyum-panel__table--labelled)').forEach(function (table) {
        var headings = [];
        var headRow = table.querySelector('tr');
        if (headRow === null || headRow.querySelector('th') === null) return;
        headRow.querySelectorAll('th').forEach(function (th) {
            for (var i = 0; i < (th.colSpan || 1); i++) headings.push(th.textContent.trim());
        });
        table.classList.add('tomyum-panel__table--labelled');
        table.querySelectorAll('tr').forEach(function (row) {
            var column = 0;
            row.querySelectorAll(':scope > td').forEach(function (td) {
                if (headings[column]) td.dataset.label = headings[column];
                column += td.colSpan || 1;
            });
        });
    });
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', tomyumLabelPanelTables, { once: true });
    } else {
        tomyumLabelPanelTables();
    }

    // Registered once per page load (Turbo runs this again on every visit; the listener stays).
    if (!window.tomyumPanelDialog) {
        window.tomyumPanelDialog = true;
        document.addEventListener('click', function (event) {
            var button = event.target.closest('[data-panel-ask]');
            if (button === null || button.form === null) return;
            event.preventDefault();

            var dialog = document.querySelector('.js-panel-dialog');
            var field = dialog.querySelector('.js-panel-dialog-field');
            var fieldName = button.dataset.panelField || null;
            var confirm = dialog.querySelector('.js-panel-dialog-confirm');

            dialog.querySelector('.js-panel-dialog-question').textContent = button.dataset.panelAsk;
            dialog.querySelector('.js-panel-dialog-field-wrap').hidden = fieldName === null;
            dialog.querySelector('.js-panel-dialog-label').textContent = button.dataset.panelLabel || 'Reason';
            field.value = '';
            field.required = button.dataset.panelRequired !== undefined;
            confirm.textContent = button.dataset.panelConfirm || 'OK';
            confirm.classList.toggle('btn-osu-big--danger', button.dataset.panelDanger !== undefined);

            dialog.onclose = function () {
                if (dialog.returnValue !== 'confirm') return;
                if (fieldName !== null) button.form.elements[fieldName].value = field.value;
                button.form.requestSubmit(button);
            };
            dialog.showModal();
            if (fieldName !== null) field.focus();
        });
    }

    function tomyumSyncPanelNavAria(nav) {
        nav.querySelectorAll('[data-click-menu-target]').forEach(function (toggle) {
            toggle.setAttribute('aria-expanded', toggle.classList.contains('js-click-menu--active') ? 'true' : 'false');
        });
    }

    function tomyumInitPanelNav() {
        document.querySelectorAll('[data-panel-nav]').forEach(function (nav) {
            tomyumSyncPanelNavAria(nav);
            if (nav.dataset.panelNavObserved === '1') return;
            nav.dataset.panelNavObserved = '1';

            if (typeof MutationObserver !== 'undefined') {
                new MutationObserver(function () {
                    tomyumSyncPanelNavAria(nav);
                }).observe(nav, { attributes: true, attributeFilter: ['class'], subtree: true });
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', tomyumInitPanelNav, { once: true });
    } else {
        tomyumInitPanelNav();
    }

    if (!window.tomyumPanelNav) {
        window.tomyumPanelNav = true;
        document.addEventListener('turbo:load', tomyumInitPanelNav);

        var closeActivePanelMenu = function (nav, returnFocus) {
            var activeToggle = nav.querySelector('.js-click-menu--active[data-click-menu-target]');
            if (activeToggle === null) return false;
            activeToggle.click();
            if (returnFocus) activeToggle.focus();
            return true;
        };

        var openPanelDropdown = function (toggle, focusPosition) {
            if (!toggle.classList.contains('js-click-menu--active')) {
                toggle.click();
            }
            if (!focusPosition) return;
            var menuId = toggle.getAttribute('aria-controls');
            var menu = menuId ? document.getElementById(menuId) : null;
            if (menu === null) return;
            var items = Array.from(menu.querySelectorAll('[role="menuitem"]'));
            if (items.length === 0) return;
            (focusPosition === 'last' ? items[items.length - 1] : items[0]).focus();
        };

        document.addEventListener('click', function (event) {
            var groupToggle = event.target.closest('[data-panel-nav-mobile-group]');
            if (groupToggle === null) return;
            var targetId = groupToggle.getAttribute('aria-controls');
            var children = targetId ? document.getElementById(targetId) : null;
            if (children === null) return;
            var expanded = groupToggle.getAttribute('aria-expanded') === 'true';
            groupToggle.setAttribute('aria-expanded', expanded ? 'false' : 'true');
            children.hidden = expanded;
        });

        document.addEventListener('keydown', function (event) {
            var nav = document.querySelector('[data-panel-nav]');
            if (nav === null) return;

            if (event.key === 'Escape') {
                if (closeActivePanelMenu(nav, true)) {
                    event.preventDefault();
                }
                return;
            }

            if (event.key === 'Tab') {
                var openToggle = nav.querySelector('.js-click-menu--active[data-click-menu-target]');
                if (openToggle !== null) {
                    var openContainer = openToggle.closest('[data-panel-nav-dropdown], [data-panel-nav-mobile]');
                    setTimeout(function () {
                        if (
                            openToggle.classList.contains('js-click-menu--active') &&
                            openContainer !== null &&
                            !openContainer.contains(document.activeElement)
                        ) {
                            openToggle.click();
                        }
                    }, 0);
                }
                return;
            }

            var mobileToggle = event.target.closest('[data-panel-nav-mobile-toggle]');
            if (mobileToggle !== null && event.key === 'ArrowDown') {
                event.preventDefault();
                if (!mobileToggle.classList.contains('js-click-menu--active')) {
                    mobileToggle.click();
                }
                var mobileMenu = nav.querySelector('[data-panel-nav-mobile-menu]');
                var firstMobileItem = mobileMenu ? mobileMenu.querySelector('a, button') : null;
                if (firstMobileItem !== null) firstMobileItem.focus();
                return;
            }

            var list = event.target.closest('[data-panel-nav] .header-nav-v4--list');
            if (list === null) return;

            var topItems = Array.from(list.querySelectorAll(':scope > .header-nav-v4__item > .header-nav-v4__link'));
            if (topItems.length === 0) return;

            var topTrigger = event.target.closest('.header-nav-v4__link');
            var topIndex = topTrigger !== null ? topItems.indexOf(topTrigger) : -1;

            if (topIndex !== -1) {
                var isDropdown = topTrigger.hasAttribute('data-panel-nav-toggle');
                if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') {
                    event.preventDefault();
                    var delta = event.key === 'ArrowRight' ? 1 : -1;
                    var nextTop = topItems[(topIndex + delta + topItems.length) % topItems.length];
                    var hadOpen = list.querySelector('.js-click-menu--active[data-panel-nav-toggle]') !== null;
                    if (hadOpen) {
                        if (nextTop.hasAttribute('data-panel-nav-toggle')) {
                            openPanelDropdown(nextTop, null);
                        } else {
                            closeActivePanelMenu(nav, false);
                        }
                    }
                    nextTop.focus();
                } else if (event.key === 'Home') {
                    event.preventDefault();
                    topItems[0].focus();
                } else if (event.key === 'End') {
                    event.preventDefault();
                    topItems[topItems.length - 1].focus();
                } else if (isDropdown && event.key === 'ArrowDown') {
                    event.preventDefault();
                    openPanelDropdown(topTrigger, 'first');
                } else if (isDropdown && event.key === 'ArrowUp') {
                    event.preventDefault();
                    openPanelDropdown(topTrigger, 'last');
                } else if (isDropdown && (event.key === 'Enter' || event.key === ' ')) {
                    event.preventDefault();
                    if (topTrigger.classList.contains('js-click-menu--active')) {
                        closeActivePanelMenu(nav, true);
                    } else {
                        openPanelDropdown(topTrigger, 'first');
                    }
                }
                return;
            }

            var menu = event.target.closest('[data-panel-nav-menu]');
            if (menu === null) return;

            var menuItems = Array.from(menu.querySelectorAll('[role="menuitem"]'));
            var itemIndex = menuItems.indexOf(event.target.closest('[role="menuitem"]'));
            if (itemIndex === -1) return;

            if (event.key === 'ArrowDown') {
                event.preventDefault();
                menuItems[(itemIndex + 1) % menuItems.length].focus();
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                menuItems[(itemIndex - 1 + menuItems.length) % menuItems.length].focus();
            } else if (event.key === 'Home') {
                event.preventDefault();
                menuItems[0].focus();
            } else if (event.key === 'End') {
                event.preventDefault();
                menuItems[menuItems.length - 1].focus();
            } else if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') {
                event.preventDefault();
                var parentDropdown = menu.closest('[data-panel-nav-dropdown]');
                var parentToggle = parentDropdown ? parentDropdown.querySelector('[data-panel-nav-toggle]') : null;
                var parentIndex = parentToggle !== null ? topItems.indexOf(parentToggle) : -1;
                if (parentIndex === -1) return;
                var dir = event.key === 'ArrowRight' ? 1 : -1;
                var adjacentTop = topItems[(parentIndex + dir + topItems.length) % topItems.length];
                if (adjacentTop.hasAttribute('data-panel-nav-toggle')) {
                    openPanelDropdown(adjacentTop, 'first');
                } else {
                    closeActivePanelMenu(nav, false);
                    adjacentTop.focus();
                }
            }
        });
    }
</script>
