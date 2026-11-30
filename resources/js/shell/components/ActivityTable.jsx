import React, { useMemo, useState } from 'react';
import { interpolate } from '../../summary/i18n.js';

// Aktivität je Person als sortierbare Tabelle: Tages-Heatmap mit zwei Spuren
// (Commits / Review-Arbeit), zwei geteilte Balken auf je eigener linearer Skala
// mit Team-Median, Fix-Anteil, gemergte PRs, aktive Tage. Klick auf eine Zeile
// zeigt die Tagessäulen aller vier Kategorien.

const LANES = {
    commits: {
        kinds: ['coding', 'fixing'],
        levels: [
            'bg-indigo-200 dark:bg-indigo-900',
            'bg-indigo-400 dark:bg-indigo-700',
            'bg-indigo-600 dark:bg-indigo-500',
            'bg-indigo-800 dark:bg-indigo-300',
        ],
        main: 'bg-indigo-600 dark:bg-indigo-400',
        sub: 'bg-indigo-300 dark:bg-indigo-700',
    },
    review: {
        kinds: ['review', 'replies'],
        levels: [
            'bg-amber-200 dark:bg-amber-900',
            'bg-amber-400 dark:bg-amber-700',
            'bg-amber-600 dark:bg-amber-500',
            'bg-amber-800 dark:bg-amber-300',
        ],
        main: 'bg-amber-600 dark:bg-amber-500',
        sub: 'bg-amber-300 dark:bg-amber-800',
    },
};

const DETAIL_BG = {
    coding: LANES.commits.main,
    fixing: LANES.commits.sub,
    review: LANES.review.main,
    replies: LANES.review.sub,
};

const EMPTY_WEEKDAY = 'bg-gray-200 dark:bg-gray-600';

const laneValue = (day, lane) => LANES[lane].kinds.reduce((s, k) => s + day[k], 0);

function quantiles(values) {
    const v = values.filter((x) => x > 0).sort((a, b) => a - b);
    if (v.length === 0) return [1, 1, 1];
    const q = (p) => v[Math.min(v.length - 1, Math.floor(p * v.length))];
    return [q(0.25), q(0.5), q(0.75)];
}

function level(value, [q1, q2, q3]) {
    if (value <= 0) return -1;
    if (value <= q1) return 0;
    if (value <= q2) return 1;
    if (value <= q3) return 2;
    return 3;
}

function median(values) {
    const v = [...values].sort((a, b) => a - b);
    if (v.length === 0) return 0;
    const m = Math.floor(v.length / 2);
    return v.length % 2 ? v[m] : (v[m - 1] + v[m]) / 2;
}

const dayLabel = (iso) => {
    const [, m, d] = iso.split('-');
    return `${d}.${m}.`;
};
const isMonday = (iso) => new Date(`${iso}T12:00:00`).getDay() === 1;

function DayStrip({ days, bins, hoveredDay, onHoverDay, strings }) {
    return (
        <div className="flex flex-col gap-[3px]" onMouseLeave={() => onHoverDay(null)}>
            {['commits', 'review'].map((lane) => (
                <div key={lane} className="flex gap-[2px]">
                    {days.map((d, i) => {
                        const lv = level(laneValue(d, lane), bins[lane]);
                        const tone = lv >= 0 ? LANES[lane].levels[lv] : d.weekend ? 'bg-transparent' : EMPTY_WEEKDAY;
                        return (
                            <div
                                key={d.date}
                                onMouseEnter={() => onHoverDay(d.date)}
                                title={`${dayLabel(d.date)} · ${['coding', 'fixing', 'review', 'replies']
                                    .map((k) => `${strings.activity_kinds[k]} ${d[k]}`)
                                    .join(' · ')}`}
                                className={
                                    'h-[11px] w-[11px] shrink-0 rounded-[2px] ' +
                                    tone +
                                    (i > 0 && isMonday(d.date) ? ' ms-[5px]' : '') +
                                    (hoveredDay === d.date ? ' ring-2 ring-gray-900/60 dark:ring-white/70' : '')
                                }
                            />
                        );
                    })}
                </div>
            ))}
        </div>
    );
}

function SplitBar({ main, sub, max, med, lane, title }) {
    const total = main + sub;
    return (
        <div className="flex items-center gap-2" title={title}>
            <div className="relative h-3 flex-1">
                <div className="flex h-full overflow-hidden rounded-sm" style={{ width: `${(total / max) * 100}%` }}>
                    {main > 0 && <div className={LANES[lane].main} style={{ flexGrow: main, flexBasis: 0 }} />}
                    {sub > 0 && <div className={'ms-[2px] ' + LANES[lane].sub} style={{ flexGrow: sub, flexBasis: 0 }} />}
                </div>
                <div className="absolute -top-0.5 -bottom-0.5 w-px bg-gray-500 dark:bg-gray-400" style={{ left: `${(med / max) * 100}%` }} />
            </div>
            <span className="w-10 text-right text-sm tabular-nums text-gray-700 dark:text-gray-300">{total}</span>
        </div>
    );
}

function PersonDetail({ days, strings }) {
    const max = Math.max(1, ...days.map((d) => d.coding + d.fixing + d.review + d.replies));
    const kinds = ['coding', 'fixing', 'review', 'replies'];

    return (
        <div className="px-3 pb-4 pt-2">
            <div className="mb-2 flex flex-wrap gap-3 text-xs text-gray-500 dark:text-gray-400">
                {kinds.map((k) => (
                    <span key={k} className="inline-flex items-center gap-1">
                        <span className={'h-2.5 w-2.5 rounded-sm ' + DETAIL_BG[k]} />
                        {strings.activity_kinds[k]}
                    </span>
                ))}
            </div>
            <div className="flex h-32 items-end gap-[3px]">
                {days.map((d) => {
                    const total = kinds.reduce((s, k) => s + d[k], 0);
                    return (
                        <div
                            key={d.date}
                            className={'flex h-full flex-1 flex-col justify-end rounded-sm ' + (d.weekend ? 'bg-gray-50 dark:bg-gray-700/30' : '')}
                            title={`${dayLabel(d.date)} · ${kinds.map((k) => `${strings.activity_kinds[k]} ${d[k]}`).join(' · ')}`}
                        >
                            {total > 0 && (
                                <div className="flex w-full flex-col-reverse gap-[2px]" style={{ height: `${(total / max) * 100}%` }}>
                                    {kinds.map((k) =>
                                        d[k] ? (
                                            <div
                                                key={k}
                                                className={'min-h-[2px] w-full first:rounded-b-sm last:rounded-t-sm ' + DETAIL_BG[k]}
                                                style={{ flexGrow: d[k], flexBasis: 0 }}
                                            />
                                        ) : null,
                                    )}
                                </div>
                            )}
                        </div>
                    );
                })}
            </div>
            <div className="mt-1 flex gap-[3px] text-[10px] text-gray-400 dark:text-gray-500">
                {days.map((d) => (
                    <div key={d.date} className="flex-1 text-center">
                        {isMonday(d.date) ? dayLabel(d.date) : ''}
                    </div>
                ))}
            </div>
        </div>
    );
}

const SORTS = {
    name: (p) => p.name,
    review: (p) => p.totals.review + p.totals.replies,
    commits: (p) => p.totals.coding + p.totals.fixing,
    fixShare: (p) => p.fixShare ?? -1,
    mergedPrs: (p) => p.mergedPrs,
    activeDays: (p) => p.activeDays,
};

export default function ActivityTable({ people, strings, card }) {
    const [sort, setSort] = useState({ key: 'review', dir: -1 });
    const [hoveredDay, setHoveredDay] = useState(null);
    const [expanded, setExpanded] = useState(null);

    const rows = useMemo(
        () =>
            people.map((p) => {
                const commits = p.totals.coding + p.totals.fixing;
                return { ...p, fixShare: commits > 0 ? Math.round((100 * p.totals.fixing) / commits) : null };
            }),
        [people],
    );

    const scales = useMemo(() => {
        const allDays = rows.flatMap((p) => p.days);
        return {
            bins: {
                commits: quantiles(allDays.map((d) => laneValue(d, 'commits'))),
                review: quantiles(allDays.map((d) => laneValue(d, 'review'))),
            },
            maxCommits: Math.max(1, ...rows.map(SORTS.commits)),
            maxReview: Math.max(1, ...rows.map(SORTS.review)),
            medCommits: median(rows.map(SORTS.commits)),
            medReview: median(rows.map(SORTS.review)),
        };
    }, [rows]);

    const sorted = useMemo(() => {
        const get = SORTS[sort.key];
        const others = rows
            .filter((p) => !p.pinned)
            .sort((a, b) => {
                const x = get(a);
                const y = get(b);
                return (typeof x === 'string' ? x.localeCompare(y) : x - y) * sort.dir;
            });
        return [...rows.filter((p) => p.pinned), ...others];
    }, [rows, sort]);

    const days = rows[0]?.days ?? [];
    const head = (key, label, align = 'text-right', title = undefined) => (
        <button
            type="button"
            title={title}
            onClick={() => setSort((s) => ({ key, dir: s.key === key ? -s.dir : key === 'name' ? 1 : -1 }))}
            className={'w-full whitespace-nowrap font-medium hover:text-gray-700 dark:hover:text-gray-200 ' + align + (sort.key === key ? ' text-gray-700 dark:text-gray-200' : '')}
        >
            {label}
            {sort.key === key ? (sort.dir < 0 ? ' ↓' : ' ↑') : ''}
        </button>
    );

    const GRID = 'grid grid-cols-[9rem_auto_minmax(8rem,1fr)_minmax(8rem,1fr)_3.5rem_3.5rem_3.5rem] items-center gap-x-4';

    return (
        <div className={`${card} overflow-x-auto p-4`}>
            <div className="mb-3 flex flex-wrap gap-x-5 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
                {['commits', 'review'].map((lane) => (
                    <span key={lane} className="inline-flex items-center gap-1.5">
                        <span className="flex gap-[2px]">
                            {LANES[lane].levels.map((c) => (
                                <span key={c} className={'h-2.5 w-2.5 rounded-[2px] ' + c} />
                            ))}
                        </span>
                        {strings.activity_lane[lane]}
                    </span>
                ))}
                <span className="inline-flex items-center gap-1.5">
                    <span className={'h-2.5 w-2.5 rounded-[2px] ' + EMPTY_WEEKDAY} />
                    {strings.activity_idle}
                </span>
                <span className="inline-flex items-center gap-1.5">
                    <span className="h-3 w-px bg-gray-500 dark:bg-gray-400" />
                    {strings.activity_median}
                </span>
            </div>

            <div className="min-w-[60rem]">
                <div className={GRID + ' border-b border-gray-100 pb-2 text-xs text-gray-400 dark:border-gray-700 dark:text-gray-500'}>
                    {head('name', strings.col_person, 'text-left')}
                    <div className="flex gap-[2px]">
                        {days.map((d, i) => (
                            <div key={d.date} className={'w-[11px] shrink-0 overflow-visible whitespace-nowrap text-[10px]' + (i > 0 && isMonday(d.date) ? ' ms-[5px]' : '')}>
                                {isMonday(d.date) ? dayLabel(d.date) : ''}
                            </div>
                        ))}
                    </div>
                    {head('commits', strings.activity_lane.commits, 'text-right', strings.activity_col_commits)}
                    {head('review', strings.activity_lane.review, 'text-right', strings.activity_col_review)}
                    {head('fixShare', strings.activity_col_fix)}
                    {head('mergedPrs', strings.activity_col_merged)}
                    {head('activeDays', strings.activity_col_active)}
                </div>

                {sorted.map((p) => (
                    <div
                        key={p.login}
                        className={'border-b border-gray-50 last:border-0 dark:border-gray-700/60' + (p.pinned ? ' bg-indigo-50/50 dark:bg-indigo-900/15' : '')}
                    >
                        <div
                            role="button"
                            tabIndex={0}
                            onClick={() => setExpanded((e) => (e === p.login ? null : p.login))}
                            onKeyDown={(e) => (e.key === 'Enter' || e.key === ' ') && setExpanded((x) => (x === p.login ? null : p.login))}
                            className={GRID + ' cursor-pointer py-2 hover:bg-gray-50 dark:hover:bg-gray-700/30'}
                        >
                            <div className="truncate text-sm font-medium text-gray-900 dark:text-gray-100" title={p.name}>
                                <span className="me-1 text-gray-400">{expanded === p.login ? '▾' : '▸'}</span>
                                {p.name}
                            </div>
                            <DayStrip days={p.days} bins={scales.bins} hoveredDay={hoveredDay} onHoverDay={setHoveredDay} strings={strings} />
                            <SplitBar
                                main={p.totals.coding}
                                sub={p.totals.fixing}
                                max={scales.maxCommits}
                                med={scales.medCommits}
                                lane="commits"
                                title={interpolate(strings.activity_bar_commits, { coding: p.totals.coding, fixing: p.totals.fixing })}
                            />
                            <SplitBar
                                main={p.totals.review}
                                sub={p.totals.replies}
                                max={scales.maxReview}
                                med={scales.medReview}
                                lane="review"
                                title={interpolate(strings.activity_bar_review, { review: p.totals.review, replies: p.totals.replies })}
                            />
                            <div className="text-right text-sm tabular-nums text-gray-700 dark:text-gray-300">{p.fixShare === null ? '—' : `${p.fixShare} %`}</div>
                            <div className="text-right text-sm tabular-nums text-gray-700 dark:text-gray-300">{p.mergedPrs}</div>
                            <div className="text-right text-sm tabular-nums text-gray-700 dark:text-gray-300">{p.activeDays}</div>
                        </div>
                        {expanded === p.login && <PersonDetail days={p.days} strings={strings} />}
                    </div>
                ))}
            </div>
            {people.length === 0 && <p className="text-sm text-gray-400">{strings.empty}</p>}
        </div>
    );
}
