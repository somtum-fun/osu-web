// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

import { PopupMenuPersistent } from 'components/popup-menu-persistent';
import { ReportReportable } from 'components/report-reportable';
import ScorePin from 'components/score-pin';
import { ScoreJsonForShow } from 'interfaces/score-json';
import { route } from 'laroute';
import core from 'osu-core-singleton';
import * as React from 'react';
import { trans } from 'utils/lang';
import { canBeReported, hasReplay } from 'utils/score-helper';
import RenderButton from './render-button';

interface Props {
  score: ScoreJsonForShow;
}

export default function Buttons(props: Props) {
  const visibleMenuItems = new Set<string>();
  const isDroid = props.score.mods.some((mod) => mod.acronym === 'DR');

  if (canBeReported(props.score)) {
    visibleMenuItems.add('report');
  }

  if (core.scorePins.canBePinned(props.score)) {
    visibleMenuItems.add('pin');
  }

  return (
    <div className='score-buttons'>
      {hasReplay(props.score) && (
        <a
          className='js-login-required--click btn-osu-big btn-osu-big--rounded'
          href={(props.score as { tomyum_replay_url?: string | null }).tomyum_replay_url ?? route('scores.download', { score: props.score.id })}
        >
          {trans('users.show.extra.top_ranks.download_replay')}
        </a>
      )}

      {/* TomYum: o!rdr renders osu! replays (except osu!droid, which o!rdr doesn't support). */}
      {hasReplay(props.score) && props.score.ruleset_id === 0 && !isDroid && core.currentUser != null && (
        <RenderButton scoreId={props.score.id} />
      )}

      {isDroid && props.score.ruleset_id < 10 && (
        <button
          className='btn-osu-big btn-osu-big--rounded'
          disabled
          title="o!rdr doesn't support osu!droid mod replays."
          type='button'
        >
          <i className='fas fa-film' /> Render not available (osu!droid)
        </button>
      )}

      {/* TomYum: a custom ruleset's play can't be rendered (o!rdr plays osu! replays only), so say so. */}
      {props.score.ruleset_id >= 10 && (
        <button
          className='btn-osu-big btn-osu-big--rounded'
          disabled
          title="o!rdr only renders osu! plays, so custom rulesets' plays can't be rendered."
          type='button'
        >
          <i className='fas fa-film' /> Render not available (custom ruleset)
        </button>
      )}

      {visibleMenuItems.size > 0 && (
        <div className='score-buttons__menu'>
          <PopupMenuPersistent>
            {(state) => (
              <div className='simple-menu'>
                {visibleMenuItems.has('pin') &&
                  <ScorePin
                    className='simple-menu__item'
                    onUpdate={state.dismiss}
                    score={props.score}
                  />
                }
                {visibleMenuItems.has('report') &&
                  <ReportReportable
                    className='simple-menu__item'
                    onFormOpen={state.dismiss}
                    reportableId={props.score.id.toString()}
                    reportableType={props.score.type}
                    user={props.score.user}
                  />
                }
              </div>
            )}
          </PopupMenuPersistent>
        </div>
      )}
    </div>
  );
}
