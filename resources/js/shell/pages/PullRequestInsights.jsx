import React, { useState } from 'react';
import { Head } from '@inertiajs/react';
import AppShell from '../AppShell.jsx';
import PageBands from '../components/PageBands.jsx';
import ActivityTable from '../components/ActivityTable.jsx';
import { interpolate } from '../../summary/i18n.js';
import { PILL, deComma, relativeTime } from '../../stats/format.js';

// PR-Insights: Auswertung kommt fertig vom Server (InsightsPresenter).

const CARD = 'rounded-lg bg-white dark:bg-gray-800 ring-1 ring-gray-200 dark:ring-gray-700';
const TH = 'px-3 py-2 font-medium';
const TD = 'px-3 py-2 whitespace-nowrap';

const ORIGIN_BAR = {
    sure: 'bg-indigo-600 dark:bg-indigo-400',
    likely: 'bg-indigo-300 dark:bg-indigo-700',
    none: 'bg-gray-200 dark:bg-gray-600',
};

const ORIGIN_PILL = {
    sure: 'bg-indigo-100 text-indigo-800 dark:bg-indigo-900/50 dark:text-indigo-200',
    likely: 'bg-indigo-50 text-indigo-600 dark:bg-indigo-900/20 dark:text-indigo-300',
    none: PILL.gray,
    bot: PILL.gray,
};

const CI_DOT = {
    SUCCESS: 'bg-green-500',
    FAILURE: 'bg-red-500',
    ERROR: 'bg-red-500',
    PENDING: 'bg-amber-400',
    EXPECTED: 'bg-amber-400',
};

const dash = '—';
const hours = (h, s) => (h === null || h === undefined ? dash : h >= 48 ? interpolate(s.days, { n: deComma(h / 24) }) : interpolate(s.hours, { n: deComma(h) }));
const pct = (v) => (v === null || v === undefined ? dash : `${v} %`);
const num = (v) => (v === null || v === undefined ? dash : deComma(v));

function Section({ title, sub, children }) {
    return (
        <section>
            <h2 className="font-semibold text-gray-900 dark:text-gray-100">{title}</h2>
            {sub && <p className="mb-2 text-xs text-gray-500 dark:text-gray-400">{sub}</p>}
            <div className={sub ? '' : 'mt-2'}>{children}</div>
        </section>
    );
}

function OriginPill({ origin, signals, strings }) {
    const title = (signals || []).map((sig) => strings.signals[sig.replace(/^fingerprint:/, '')] || sig.replace(/^fingerprint:/, '')).join(', ');

    return (
        <span title={title} className={'rounded-full px-2 py-0.5 text-xs font-medium ' + (ORIGIN_PILL[origin] || PILL.gray)}>
            {strings.origin[origin] || origin}
        </span>
    );
}

function PrLink({ pr }) {
    return (
        <a href={pr.url} target="_blank" rel="noreferrer" className="text-indigo-700 hover:underline dark:text-indigo-400">
            <span className="font-mono">#{pr.number}</span> <span className="text-gray-700 dark:text-gray-300">{pr.title}</span>
        </a>
    );
}

function Legend({ strings }) {
    return (
        <div className="flex flex-wrap gap-3 text-xs text-gray-500 dark:text-gray-400">
            {['sure', 'likely', 'none'].map((o) => (
                <span key={o} className="inline-flex items-center gap-1">
                    <span className={'h-2.5 w-2.5 rounded-sm ' + ORIGIN_BAR[o]} />
                    {strings.origin[o]}
                </span>
            ))}
        </div>
    );
}

function LiveCard({ person, strings }) {
    return (
        <div className={`${CARD} p-4` + (person.pinned ? ' ring-2 ring-indigo-300 dark:ring-indigo-600' : '')}>
            <div className="flex items-baseline justify-between gap-2">
                <div className="font-semibold text-gray-900 dark:text-gray-100">{person.name}</div>
                {person.focus && (
                    <span className="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600 dark:bg-gray-700 dark:text-gray-300">
                        {strings.focus[person.focus]}
                    </span>
                )}
            </div>
            <div className="mt-1 text-xs text-gray-500 dark:text-gray-400">
                {[
                    person.coding ? interpolate(strings.commits_coding, { n: person.coding }) : null,
                    person.fixing ? interpolate(strings.commits_fixing, { n: person.fixing }) : null,
                    person.reviews ? interpolate(strings.reviews_given, { n: person.reviews, ai: person.aiReviews }) : null,
                ]
                    .filter(Boolean)
                    .join(' · ') || relativeTime(person.lastActivityAt) || dash}
            </div>

            {person.openPrs.length > 0 && (
                <div className="mt-3">
                    <div className="text-xs font-medium text-gray-400 dark:text-gray-500">{strings.open_prs}</div>
                    <ul className="mt-1 space-y-1.5 text-sm">
                        {person.openPrs.map((pr) => (
                            <li key={pr.number} className="flex items-start gap-2">
                                <span className={'mt-1.5 h-2 w-2 shrink-0 rounded-full ' + (CI_DOT[pr.ci] || 'bg-gray-300 dark:bg-gray-600')} title={pr.ci || ''} />
                                <div className="min-w-0 flex-1">
                                    <div className="truncate">
                                        <PrLink pr={pr} />
                                    </div>
                                    <div className="mt-0.5 flex flex-wrap items-center gap-1.5 text-xs text-gray-500 dark:text-gray-400">
                                        <OriginPill origin={pr.ai} signals={pr.signals} strings={strings} />
                                        {pr.draft && <span className={'rounded-full px-2 py-0.5 ' + PILL.gray}>{strings.draft}</span>}
                                        {pr.jira && <span className="font-mono">{pr.jira}</span>}
                                        {pr.lastCommitAt && <span>{relativeTime(pr.lastCommitAt)}</span>}
                                        {pr.pendingReviewers.length > 0 && (
                                            <span>
                                                {strings.waiting_for} {pr.pendingReviewers.join(', ')}
                                            </span>
                                        )}
                                    </div>
                                </div>
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            {person.pendingReviews.length > 0 && (
                <div className="mt-3">
                    <div className="text-xs font-medium text-gray-400 dark:text-gray-500">{strings.pending_reviews}</div>
                    <ul className="mt-1 space-y-1 text-sm">
                        {person.pendingReviews.map((pr) => (
                            <li key={pr.number} className="truncate">
                                <PrLink pr={pr} />
                                <span className="ms-1 text-xs text-gray-500 dark:text-gray-400">
                                    · {pr.author}
                                    {pr.since && ` · ${strings.since} ${relativeTime(pr.since)}`}
                                </span>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </div>
    );
}

function WeeklyChart({ weekly, strings }) {
    const max = Math.max(1, ...weekly.map((w) => w.total));

    return (
        <div className={`${CARD} p-4`}>
            <div className="flex h-40 items-end gap-2">
                {weekly.map((w) => (
                    <div key={w.label} className="flex h-full flex-1 flex-col justify-end" title={`${w.label}: ${w.sure} / ${w.likely} / ${w.none}`}>
                        <div className="mb-1 text-center text-xs text-gray-500 dark:text-gray-400">{w.total || ''}</div>
                        <div className="flex flex-col-reverse overflow-hidden rounded-sm" style={{ height: `${(w.total / max) * 100}%` }}>
                            {['sure', 'likely', 'none'].map((o) =>
                                w[o] ? <div key={o} className={ORIGIN_BAR[o]} style={{ height: `${(w[o] / w.total) * 100}%` }} /> : null,
                            )}
                        </div>
                    </div>
                ))}
            </div>
            <div className="mt-1 flex gap-2 border-t border-gray-100 pt-1 dark:border-gray-700">
                {weekly.map((w) => (
                    <div key={w.label} className="flex-1 text-center text-[11px] text-gray-400 dark:text-gray-500">
                        <div>{w.label}</div>
                        <div className="text-gray-600 dark:text-gray-300">{w.total ? `${Math.round((100 * w.withTests) / w.total)} %` : ''}</div>
                    </div>
                ))}
            </div>
            <div className="mt-3">
                <Legend strings={strings} />
            </div>
        </div>
    );
}

function Compare({ compare, strings }) {
    const rows = [
        ['m_prs', (b) => `${b.prs} / ${b.merged}`],
        ['m_lead', (b) => hours(b.medianLeadHours, strings)],
        ['m_cr', (b) => num(b.crRounds)],
        ['m_test_share', (b) => pct(b.testShare)],
        ['m_test_ratio', (b) => num(b.testRatio)],
        ['m_red', (b) => num(b.redCommits)],
        ['m_size', (b) => (b.medianSize === null ? dash : Math.round(b.medianSize))],
        ['m_reverts', (b) => b.reverts],
    ];

    return (
        <div className={`${CARD} overflow-hidden`}>
            <table className="w-full text-sm">
                <thead>
                    <tr className="border-b border-gray-100 text-left text-xs text-gray-400 dark:border-gray-700 dark:text-gray-500">
                        <th className={TH} />
                        <th className={TH + ' text-right'}>{strings.compare_ai}</th>
                        <th className={TH + ' text-right'}>{strings.compare_none}</th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map(([key, fmt]) => (
                        <tr key={key} className="border-b border-gray-50 last:border-0 dark:border-gray-700/60">
                            <td className="px-3 py-1.5 text-gray-500 dark:text-gray-400">{strings[key]}</td>
                            <td className="px-3 py-1.5 text-right font-semibold text-gray-800 dark:text-gray-200">{fmt(compare.ai)}</td>
                            <td className="px-3 py-1.5 text-right font-semibold text-gray-800 dark:text-gray-200">{fmt(compare.none)}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function Table({ head, children }) {
    return (
        <div className={`${CARD} overflow-x-auto`}>
            <table className="w-full text-sm">
                <thead>
                    <tr className="border-b border-gray-100 text-left text-xs text-gray-400 dark:border-gray-700 dark:text-gray-500">
                        {head.map((h, i) => (
                            <th key={i} className={TH + (i > 0 ? ' text-right' : '')}>
                                {h}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody className="text-gray-700 dark:text-gray-300">{children}</tbody>
            </table>
        </div>
    );
}

function Row({ cells, pinned }) {
    return (
        <tr className={'border-b border-gray-50 last:border-0 dark:border-gray-700/60' + (pinned ? ' bg-indigo-50/60 dark:bg-indigo-900/20' : '')}>
            {cells.map((c, i) => (
                <td key={i} className={TD + (i > 0 ? ' text-right' : ' font-medium text-gray-900 dark:text-gray-100')}>
                    {c}
                </td>
            ))}
        </tr>
    );
}

function AiSplit({ sure, likely, total }) {
    if (!total) return dash;

    return (
        <span className="inline-flex items-center gap-2">
            <span className="flex h-2 w-16 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700">
                <span className={ORIGIN_BAR.sure} style={{ width: `${(100 * sure) / total}%` }} />
                <span className={ORIGIN_BAR.likely} style={{ width: `${(100 * likely) / total}%` }} />
            </span>
            <span className="tabular-nums">
                {sure} / {likely}
            </span>
        </span>
    );
}

function Matrix({ matrix, strings }) {
    const max = Math.max(1, ...matrix.reviewers.flatMap((r) => Object.values(matrix.cells[r] || {})));

    return (
        <div className={`${CARD} overflow-x-auto`}>
            <table className="text-xs">
                <thead>
                    <tr>
                        <th />
                        {matrix.authors.map((a) => (
                            <th key={a} className="h-28 w-8 align-bottom font-medium text-gray-500 dark:text-gray-400">
                                <div className="w-8 origin-bottom-left translate-x-4 -rotate-45 whitespace-nowrap text-left">{a}</div>
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {matrix.reviewers.map((r) => (
                        <tr key={r}>
                            <td className="whitespace-nowrap px-3 py-1 text-right font-medium text-gray-700 dark:text-gray-300">{r}</td>
                            {matrix.authors.map((a) => {
                                const n = matrix.cells[r]?.[a] || 0;
                                return (
                                    <td key={a} className="p-0.5">
                                        <div
                                            className="flex h-7 w-8 items-center justify-center rounded text-[11px] text-gray-900 dark:text-gray-100"
                                            style={{ backgroundColor: n ? `rgba(99, 102, 241, ${0.12 + 0.75 * (n / max)})` : 'transparent' }}
                                            title={`${r} → ${a}: ${n}`}
                                        >
                                            {n || ''}
                                        </div>
                                    </td>
                                );
                            })}
                        </tr>
                    ))}
                </tbody>
            </table>
            {matrix.reviewers.length === 0 && <p className="px-4 py-6 text-center text-sm text-gray-400">{strings.empty}</p>}
        </div>
    );
}

function ListCard({ title, sub, items, render, strings }) {
    return (
        <div className={`${CARD} p-4`}>
            <div className="font-semibold text-gray-900 dark:text-gray-100">{title}</div>
            {sub && <div className="text-xs text-gray-500 dark:text-gray-400">{sub}</div>}
            <ul className="mt-2 space-y-1.5 text-sm">
                {items.map((item) => (
                    <li key={item.number} className="min-w-0">
                        <div className="truncate">
                            <PrLink pr={item} />
                        </div>
                        <div className="text-xs text-gray-500 dark:text-gray-400">{render(item)}</div>
                    </li>
                ))}
            </ul>
            {items.length === 0 && <p className="mt-2 text-sm text-gray-400 dark:text-gray-500">{strings.empty}</p>}
        </div>
    );
}

export default function PullRequestInsights({ insights, strings }) {
    const [help, setHelp] = useState(false);
    const days = { days: insights.windowDays };
    const signalLabel = (sig) => strings.signals[sig.replace(/^fingerprint:/, '')] || sig.replace(/^fingerprint:/, '');

    return (
        <>
            <Head><title>{strings.title}</title></Head>

            <PageBands
                header={
                    <div className="flex items-center justify-between gap-3">
                        <h2 className="text-xl font-semibold leading-tight text-gray-800 dark:text-gray-100">{strings.title}</h2>
                        <div className="flex items-center gap-3 text-sm text-gray-500 dark:text-gray-400">
                            <span>{insights.syncedAt ? interpolate(strings.synced, { time: relativeTime(insights.syncedAt) }) : strings.never_synced}</span>
                            <button
                                type="button"
                                onClick={() => setHelp((v) => !v)}
                                aria-expanded={help}
                                className="text-gray-400 hover:text-indigo-600 dark:text-gray-500 dark:hover:text-indigo-400"
                            >
                                <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                                    <circle cx="12" cy="12" r="10" />
                                    <path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3" />
                                    <path d="M12 17h.01" />
                                </svg>
                            </button>
                        </div>
                    </div>
                }
            />

            <div className="py-8">
                <div className="mx-auto max-w-7xl space-y-8 px-4 sm:px-6 lg:px-8">
                    {help && (
                        <ul className="list-disc space-y-1 rounded-lg border border-gray-200 bg-gray-50 p-4 ps-8 text-sm leading-relaxed text-gray-600 dark:border-gray-700 dark:bg-gray-800/50 dark:text-gray-400">
                            {strings.help.map((b, i) => (
                                <li key={i}>
                                    <span className="font-medium">{b.strong}</span>: {b.text}
                                </li>
                            ))}
                        </ul>
                    )}

                    <Section title={strings.live_title} sub={strings.live_sub}>
                        <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                            {insights.live.map((p) => (
                                <LiveCard key={p.login} person={p} strings={strings} />
                            ))}
                        </div>
                        {insights.live.length === 0 && <p className="text-sm text-gray-400">{strings.empty}</p>}
                    </Section>

                    <Section title={interpolate(strings.activity_title, days)} sub={strings.activity_sub}>
                        <ActivityTable people={insights.activity} strings={strings} card={CARD} />
                    </Section>

                    <div className="grid gap-6 lg:grid-cols-2">
                        <Section title={strings.weekly_title} sub={strings.weekly_sub}>
                            <WeeklyChart weekly={insights.weekly} strings={strings} />
                        </Section>
                        <Section title={interpolate(strings.compare_title, days)}>
                            <Compare compare={insights.compare} strings={strings} />
                        </Section>
                    </div>

                    <Section title={interpolate(strings.authors_title, days)}>
                        <Table
                            head={[strings.col_person, strings.col_prs, strings.col_ai, strings.col_ai_commits, strings.col_lead, strings.col_cr, strings.col_tests, strings.col_red, strings.col_size]}
                        >
                            {insights.authors.map((a) => (
                                <Row
                                    key={a.login}
                                    pinned={a.pinned}
                                    cells={[
                                        a.name,
                                        a.prs,
                                        <AiSplit sure={a.sure} likely={a.likely} total={a.prs} />,
                                        pct(a.aiCommitShare),
                                        hours(a.medianLeadHours, strings),
                                        num(a.crRounds),
                                        pct(a.testShare),
                                        num(a.redCommits),
                                        a.medianSize === null ? dash : Math.round(a.medianSize),
                                    ]}
                                />
                            ))}
                        </Table>
                    </Section>

                    <Section title={interpolate(strings.reviewers_title, days)}>
                        <Table
                            head={[strings.col_person, strings.col_reviews, strings.col_ai, strings.col_verdict, strings.col_comments, strings.col_response, strings.col_effective, strings.col_signals]}
                        >
                            {insights.reviewers.map((r) => (
                                <Row
                                    key={r.login}
                                    pinned={r.pinned}
                                    cells={[
                                        r.name,
                                        `${r.reviews} (${r.prs} PRs)`,
                                        <AiSplit sure={r.sure} likely={r.likely} total={r.reviews} />,
                                        `${r.approved} / ${r.changesRequested}`,
                                        num(r.avgComments),
                                        hours(r.medianResponseHours, strings),
                                        pct(r.effectiveShare),
                                        <span className="text-xs text-gray-500 dark:text-gray-400">{r.signals.map(signalLabel).join(', ') || dash}</span>,
                                    ]}
                                />
                            ))}
                        </Table>
                    </Section>

                    <Section title={strings.matrix_title} sub={strings.matrix_sub}>
                        <Matrix matrix={insights.matrix} strings={strings} />
                    </Section>

                    <Section title={interpolate(strings.lists_title, days)}>
                        <div className="grid gap-4 md:grid-cols-2">
                            <ListCard
                                title={strings.rubber_title}
                                sub={strings.rubber_sub}
                                items={insights.rubberStamps}
                                strings={strings}
                                render={(i) => interpolate(strings.rubber_row, i)}
                            />
                            <ListCard
                                title={strings.ai_only_title}
                                sub={strings.ai_only_sub}
                                items={insights.aiOnly}
                                strings={strings}
                                render={(i) => `${i.author} ← ${i.reviewers.join(', ')}`}
                            />
                            <ListCard
                                title={strings.untested_title}
                                sub={strings.untested_sub}
                                items={insights.untested}
                                strings={strings}
                                render={(i) => (
                                    <span className="inline-flex items-center gap-1.5">
                                        {interpolate(strings.untested_row, { author: i.author, n: i.prodAdditions })}
                                        <OriginPill origin={i.ai} signals={i.signals} strings={strings} />
                                    </span>
                                )}
                            />
                            <ListCard
                                title={strings.reverts_title}
                                items={insights.reverts}
                                strings={strings}
                                render={(i) => relativeTime(i.mergedAt)}
                            />
                        </div>
                    </Section>
                </div>
            </div>
        </>
    );
}

PullRequestInsights.layout = AppShell;
