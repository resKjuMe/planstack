import React, { useEffect, useMemo, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import AppShell from '../AppShell.jsx';
import { useNow } from '../../board/useNow.js';
import Flash from '../components/Flash.jsx';
import StatusToast from '../components/StatusToast.jsx';
import PageBands from '../components/PageBands.jsx';
import { ApprovalChips, ColumnIcon, StackedIcon, DecisionIcon, FindingCounts, JiraTitle, jiraKeysOf, PoBadge, FixingDot, RunningDot, ScoreBar, StateBadge, formatDate, formatRelative, ReviewStartLink, resolveCommandHref, useJiraEpics, usePullRequestLiveReload } from '../components/PullRequestParts.jsx';

// Eigene Pull Requests aus ps-review. Filter (Status, Rolle) laufen über den
// Server, Aufteilung und Sortierung clientseitig. Gruppen: laufende Reviews und Fixe, was
// ein Review braucht (keins, oder seit dem letzten gepusht), empfohlene, aber
// noch nicht von mir approvte, Reviewtes, schon ausreichend Approvtes – abschaltbar,
// am Nutzer gespeichert. Default ist der Titel; gestapelte PRs hängen dann
// eingerückt unter ihrem Parent und sind einklappbar.

const byTitle = (a, b) => (a.title ?? '').localeCompare(b.title ?? '', undefined, { numeric: true, sensitivity: 'base' });

const SORTS = {
    title: (pr) => (pr.title ?? '').toLowerCase(),
    author: (pr) => (pr.author ?? '').toLowerCase(),
    size: (pr) => pr.additions + pr.deletions,
    // Offene Freigaben zuerst (aufsteigend): vollständig ans Ende, dann nach Zahl.
    approvals: (pr) => (pr.approvals.fulfilled ? 1000 : 0) + pr.approvals.approved - pr.approvals.changesRequested * 10,
    decision: (pr) => pr.review?.decision ?? null,
    findings: (pr) => (pr.review ? pr.review.critical * 10000 + pr.review.important * 100 + pr.review.hint : null),
    criticality: (pr) => pr.review?.criticality ?? null,
    aiReviewability: (pr) => pr.review?.aiReviewability ?? null,
    poReviewLikelihood: (pr) => pr.review?.poReviewLikelihood ?? null,
    need: (pr) => pr.review?.needScore ?? null,
    reviewedAt: (pr) => pr.review?.reviewedAt ?? null,
};

// Ohne Review (null) immer ans Ende, egal in welche Richtung sortiert wird.
function compare(a, b, key, dir) {
    const va = SORTS[key](a);
    const vb = SORTS[key](b);
    if (va === null && vb === null) return 0;
    if (va === null) return 1;
    if (vb === null) return -1;
    const result = va < vb ? -1 : va > vb ? 1 : 0;
    return dir === 'asc' ? result : -result;
}

// Parent ist der PR im selben Repo, dessen Branch das Ziel dieses PR ist (wie im
// Tampermonkey-Skript git-colors). Liegt der Parent nicht in der Liste, ist der
// PR selbst Wurzel. Ergebnis: Zeilen in Baumreihenfolge mit Einrücktiefe und
// Zahl der Nachfahren (folgen direkt darauf).
function asTree(list, dir) {
    const sign = dir === 'desc' ? -1 : 1;
    const byBranch = new Map(list.map((pr) => [`${pr.repository}:${pr.branch}`, pr]));
    const children = new Map(list.map((pr) => [pr.id, []]));
    const roots = [];

    list.forEach((pr) => {
        const parent = pr.targetBranch !== 'main' ? byBranch.get(`${pr.repository}:${pr.targetBranch}`) : null;
        if (parent && parent !== pr) children.get(parent.id).push(pr);
        else roots.push(pr);
    });

    const rows = [];
    const seen = new Set();
    const walk = (pr, level) => {
        if (seen.has(pr.id)) return; // Zyklus (A → B → A) nicht endlos verfolgen
        seen.add(pr.id);
        const row = { pr, level, descendants: 0 };
        rows.push(row);
        const start = rows.length;
        children.get(pr.id).sort((a, b) => sign * byTitle(a, b)).forEach((child) => walk(child, level + 1));
        row.descendants = rows.length - start;
    };
    roots.sort((a, b) => sign * byTitle(a, b)).forEach((pr) => walk(pr, 0));
    // PRs, die nur in einem Zyklus hängen, haben keine Wurzel: ans Ende.
    list.filter((pr) => !seen.has(pr.id)).sort(byTitle).forEach((pr) => walk(pr, 0));

    return rows;
}

function arrange(list, sort) {
    return sort.key === 'title'
        ? asTree(list, sort.dir)
        : [...list].sort((a, b) => compare(a, b, sort.key, sort.dir)).map((pr) => ({ pr, level: 0, descendants: 0 }));
}

// Nachfahren eingeklappter Zeilen auslassen.
function withoutCollapsed(rows, collapsed) {
    const visible = [];
    for (let i = 0; i < rows.length; i++) {
        visible.push(rows[i]);
        if (collapsed.has(rows[i].pr.id)) i += rows[i].descendants;
    }
    return visible;
}

// Menge je Browser merken: eingeklappte Parents, gewählte Epics.
function useStoredSet(storageKey) {
    const [items, setItems] = useState(() => {
        try {
            return new Set(JSON.parse(localStorage.getItem(storageKey) ?? '[]'));
        } catch {
            return new Set();
        }
    });
    useEffect(() => {
        try {
            localStorage.setItem(storageKey, JSON.stringify([...items]));
        } catch {
            /* Privatmodus / Quota */
        }
    }, [items, storageKey]);
    const toggle = (id) => setItems((current) => {
        const next = new Set(current);
        if (!next.delete(id)) next.add(id);
        return next;
    });
    return [items, toggle, () => setItems(new Set())];
}

const NO_EPIC = '__none';

// Epic-Chips der aktuellen Liste (Epics vom Userscript planstack-jira-status).
// Mehrere gewählte Epics verknüpft ODER; gewählte, die in der Liste nicht
// vorkommen, filtern nicht.
function useEpicFilter(pullRequests) {
    const jiraEpics = useJiraEpics();
    const [selected, toggle, clear] = useStoredSet('pull-requests:epics');
    const prEpics = useMemo(() => new Map(pullRequests.map((pr) => {
        const epics = jiraKeysOf(pr).map((key) => jiraEpics[key]).filter(Boolean);
        return [pr.id, [...new Map(epics.map((epic) => [epic.key, epic])).values()]];
    })), [pullRequests, jiraEpics]);
    const chips = useMemo(() => {
        const byKey = new Map();
        let none = 0;
        prEpics.forEach((epics) => {
            if (epics.length === 0) none++;
            epics.forEach((epic) => {
                const chip = byKey.get(epic.key) ?? { key: epic.key, name: epic.name, count: 0 };
                chip.count++;
                byKey.set(epic.key, chip);
            });
        });
        if (byKey.size === 0) return [];
        const sorted = [...byKey.values()].sort((a, b) => a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' }));
        return none > 0 ? [...sorted, { key: NO_EPIC, name: null, count: none }] : sorted;
    }, [prEpics]);
    const active = new Set(chips.filter((chip) => selected.has(chip.key)).map((chip) => chip.key));
    const visible = active.size === 0 ? pullRequests : pullRequests.filter((pr) => {
        const epics = prEpics.get(pr.id);
        return epics.length === 0 ? active.has(NO_EPIC) : epics.some((epic) => active.has(epic.key));
    });
    return { chips, active, visible, toggle, clear };
}

// Merge-Queue geht vor, dann ein laufendes Review oder ein laufender Fix,
// danach ausreichend approvt: dann braucht es kein weiteres Review.
const section = (pr) => {
    if (pr.inMergeQueue) return 'merge_queue';
    if (pr.running) return 'running';
    if (pr.fixing) return 'fixing';
    if (pr.approvals.fulfilled) return 'approved';
    if (!pr.review || pr.review.stale) return 'needs_review';
    // Approve empfohlen, auf GitHub aber noch nichts von mir (eigene PRs ausgenommen).
    if (pr.review.decision === 'APPROVE' && !pr.mine.githubDecision && !pr.mine.isAuthor) return 'approve_pending';
    return 'reviewed';
};

export default function PullRequestsIndex({ filters, filterUrls, hiddenCount, grouped: initialGrouped, groupingUrl, syncUrl, skillDownloadUrl, flash, pullRequests, strings }) {
    const [sort, setSort] = useState({ key: 'title', dir: 'asc' });
    const [syncing, setSyncing] = useState(false);
    const [grouped, setGrouped] = useState(initialGrouped);
    const [collapsed, toggleCollapsed] = useStoredSet('pull-requests:collapsed');
    const epicFilter = useEpicFilter(pullRequests);
    const shown = epicFilter.visible;
    const collapsible = sort.key === 'title';
    const toggleGrouped = () => {
        setGrouped(!grouped);
        router.post(groupingUrl, { grouped: !grouped }, { preserveScroll: true, preserveState: true });
    };
    usePullRequestLiveReload(['pullRequests']);
    const sync = () => router.post(syncUrl, {}, {
        preserveScroll: true,
        onStart: () => setSyncing(true),
        onFinish: () => setSyncing(false),
    });
    const sections = useMemo(() => (grouped
        ? ['running', 'fixing', 'needs_review', 'approve_pending', 'reviewed', 'approved', 'merge_queue'].map((key) => ({
            key,
            rows: arrange(shown.filter((pr) => section(pr) === key), sort),
        })).filter((section) => section.rows.length > 0)
        : [{ key: 'all', rows: arrange(shown, sort) }]
    ), [shown, sort, grouped]);
    const hasStacks = collapsible && sections.some((section) => section.rows.some((row) => row.descendants > 0));

    const toggleSort = (key) => setSort((current) => (
        current.key === key
            ? { key, dir: current.dir === 'desc' ? 'asc' : 'desc' }
            : { key, dir: ['title', 'author', 'aiReviewability', 'approvals'].includes(key) ? 'asc' : 'desc' }
    ));

    return (
        <>
            <Head><title>{strings.title}</title></Head>

            <PageBands
                header={
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h2 className="font-semibold text-xl text-gray-800 dark:text-gray-100 leading-tight">{strings.title}</h2>
                            <p className="text-sm text-gray-500 dark:text-gray-400">{strings.subtitle}</p>
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                            <Pills current={filters.role} urls={filterUrls.role} label={(r) => (r === filters.role ? <>{strings[`role_${r}`]} <span className="opacity-75">({pullRequests.length})</span></> : strings[`role_${r}`])} />
                            <Pills current={filters.state} urls={filterUrls.state} label={(s) => strings[`state_${s}`]} />
                            {(hiddenCount > 0 || filters.hidden) && (
                                <Link
                                    href={filterUrls.hidden}
                                    preserveScroll
                                    aria-pressed={filters.hidden}
                                    title={strings.hidden_filter_hint}
                                    className={`inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-medium border shadow-sm ${filters.hidden
                                        ? 'bg-indigo-600 border-indigo-600 text-white hover:bg-indigo-700'
                                        : 'bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-300 border-gray-200 dark:border-gray-600 hover:bg-gray-50 dark:hover:bg-gray-700'}`}
                                >
                                    <svg className="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                                        <path d="M17.94 17.94A10.07 10.07 0 0112 20c-7 0-11-8-11-8a18.45 18.45 0 015.06-5.94M9.9 4.24A9.12 9.12 0 0112 4c7 0 11 8 11 8a18.5 18.5 0 01-2.16 3.19M14.12 14.12a3 3 0 11-4.24-4.24M1 1l22 22" />
                                    </svg>
                                    {strings.hidden_filter} <span className="opacity-75">({hiddenCount})</span>
                                </Link>
                            )}
                            <button
                                type="button"
                                onClick={toggleGrouped}
                                aria-pressed={grouped}
                                title={strings.grouping_hint}
                                className={`inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-medium border shadow-sm ${grouped
                                    ? 'bg-indigo-600 border-indigo-600 text-white hover:bg-indigo-700'
                                    : 'bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-300 border-gray-200 dark:border-gray-600 hover:bg-gray-50 dark:hover:bg-gray-700'}`}
                            >
                                <svg className="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                                    <path d="M3 5h18M7 10h14M7 14h14M3 19h18" />
                                </svg>
                                {strings.grouping}
                            </button>
                            <button
                                type="button"
                                onClick={sync}
                                disabled={syncing}
                                title={strings[`sync_hint_${filters.role}`]}
                                className="inline-flex items-center gap-1.5 rounded-md bg-white dark:bg-gray-800 px-3 py-1.5 text-xs font-medium text-gray-700 dark:text-gray-300 border border-gray-200 dark:border-gray-600 shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700 disabled:opacity-60 disabled:cursor-wait"
                            >
                                <svg className={`h-3.5 w-3.5 text-gray-500 dark:text-gray-400 ${syncing ? 'animate-spin' : ''}`} viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                    <path fillRule="evenodd" d="M15.312 11.424a5.5 5.5 0 01-9.201 2.466l-.312-.311h2.433a.75.75 0 000-1.5H3.989a.75.75 0 00-.75.75v4.242a.75.75 0 001.5 0v-2.43l.31.31a7 7 0 0011.712-3.138.75.75 0 00-1.449-.39zm1.23-3.723a.75.75 0 00.219-.53V2.929a.75.75 0 00-1.5 0V5.36l-.31-.31A7 7 0 003.239 8.188a.75.75 0 101.448.389A5.5 5.5 0 0113.89 6.11l.311.311h-2.432a.75.75 0 000 1.5h4.243a.75.75 0 00.53-.219z" clipRule="evenodd" />
                                </svg>
                                {syncing ? strings.syncing : strings.sync}
                            </button>
                            {/* data-native: sonst macht der globale Klick-Handler eine Inertia-Visit daraus. */}
                            <a
                                href={skillDownloadUrl}
                                data-native
                                title={strings.skill_download_hint}
                                className="inline-flex items-center gap-1.5 rounded-md bg-white dark:bg-gray-800 px-3 py-1.5 text-xs font-medium text-gray-700 dark:text-gray-300 border border-gray-200 dark:border-gray-600 shadow-sm hover:bg-gray-50 dark:hover:bg-gray-700"
                            >
                                <svg className="h-3.5 w-3.5 text-gray-500 dark:text-gray-400" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                                    <path d="M12 3v12M7 10l5 5 5-5M5 21h14" />
                                </svg>
                                {strings.skill_download}
                            </a>
                        </div>
                    </div>
                }
            />

            <div className="py-8">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <Flash error={flash?.error} />
                    <StatusToast flash={flash} />
                    {pullRequests.length === 0 ? (
                        <div className="bg-white dark:bg-gray-800 rounded-lg shadow p-8 text-center text-gray-500 dark:text-gray-400">
                            {strings.empty}
                        </div>
                    ) : (
                        <>
                        {epicFilter.chips.length > 0 && <EpicChips filter={epicFilter} strings={strings} />}
                        <div className="bg-white dark:bg-gray-800 rounded-lg shadow overflow-x-auto">
                            <table className="min-w-full text-sm">
                                <thead className="bg-gray-50 dark:bg-gray-900/40 text-left text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                    <tr>
                                        <SortHeader id="title" sort={sort} onSort={toggleSort}>{strings.col_pr}</SortHeader>
                                        <SortHeader id="author" sort={sort} onSort={toggleSort} title={strings.col_author} narrow><ColumnIcon name="author" /></SortHeader>
                                        <SortHeader id="size" sort={sort} onSort={toggleSort} title={strings.col_size} narrow><ColumnIcon name="size" /></SortHeader>
                                        <SortHeader id="approvals" sort={sort} onSort={toggleSort} title={`${strings.approvals}: ${strings.approvals_hint}`} narrow><ColumnIcon name="approvals" /></SortHeader>
                                        <SortHeader id="decision" sort={sort} onSort={toggleSort} title={strings.col_decision} narrow><ColumnIcon name="decision" /></SortHeader>
                                        <SortHeader id="findings" sort={sort} onSort={toggleSort} title={`${strings.findings}: ${strings.level_CRITICAL} / ${strings.level_IMPORTANT} / ${strings.level_HINT}`} narrow><ColumnIcon name="findings" /></SortHeader>
                                        <SortHeader id="criticality" sort={sort} onSort={toggleSort} title={strings.col_criticality} narrow><ColumnIcon name="criticality" /></SortHeader>
                                        <SortHeader id="aiReviewability" sort={sort} onSort={toggleSort} title={strings.col_ai_reviewability} narrow><ColumnIcon name="aiReviewability" /></SortHeader>
                                        <SortHeader id="poReviewLikelihood" sort={sort} onSort={toggleSort} title={`${strings.col_po_review_likelihood}: ${strings.po_review_likelihood_hint}`} narrow><ColumnIcon name="poReviewLikelihood" /></SortHeader>
                                        <SortHeader id="need" sort={sort} onSort={toggleSort} title={`${strings.col_need}: ${strings.need_hint}`} narrow><ColumnIcon name="need" /></SortHeader>
                                        <SortHeader id="reviewedAt" sort={sort} onSort={toggleSort} title={strings.col_reviewed_at} narrow><ColumnIcon name="reviewedAt" /></SortHeader>
                                    </tr>
                                </thead>
                                {sections.map((section) => (
                                    <tbody key={section.key} className="divide-y divide-gray-100 dark:divide-gray-700">
                                        {grouped && (
                                            <tr className="bg-gray-50/60 dark:bg-gray-900/20">
                                                <th colSpan={11} className="px-2 pt-4 pb-1.5 text-left text-xs font-semibold text-gray-700 dark:text-gray-200">
                                                    {strings[`section_${section.key}`]} <span className="font-normal text-gray-400">({section.rows.length})</span>
                                                </th>
                                            </tr>
                                        )}
                                        {(collapsible ? withoutCollapsed(section.rows, collapsed) : section.rows).map(({ pr, level, descendants }) => (
                                            <Row
                                                key={pr.id}
                                                pr={pr}
                                                level={level}
                                                stack={hasStacks ? { descendants, collapsed: collapsed.has(pr.id), toggle: () => toggleCollapsed(pr.id) } : null}
                                                canShare={filters.role === 'authored'}
                                                strings={strings}
                                            />
                                        ))}
                                    </tbody>
                                ))}
                            </table>
                        </div>
                        </>
                    )}
                </div>
            </div>
        </>
    );
}

function EpicChips({ filter, strings }) {
    return (
        <div className="mb-3 flex flex-wrap items-center gap-1.5" role="group" aria-label={strings.epic_filter}>
            <span className="mr-1 text-xs font-medium text-gray-500 dark:text-gray-400">{strings.epic_filter}</span>
            {filter.chips.map((chip) => {
                const on = filter.active.has(chip.key);
                const none = chip.key === NO_EPIC;
                return (
                    <button
                        key={chip.key}
                        type="button"
                        onClick={() => filter.toggle(chip.key)}
                        aria-pressed={on}
                        title={none ? strings.epic_none_hint : `${chip.key} · ${chip.name}`}
                        className={`inline-flex max-w-xs items-center gap-1 rounded-full border px-2.5 py-0.5 text-xs font-medium ${none ? 'italic' : ''} ${on
                            ? 'bg-indigo-600 border-indigo-600 text-white hover:bg-indigo-700'
                            : 'bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-300 border-gray-200 dark:border-gray-600 hover:bg-gray-50 dark:hover:bg-gray-700'}`}
                    >
                        <span className="truncate">{none ? strings.epic_none : chip.name}</span>
                        <span className="shrink-0 opacity-75">({chip.count})</span>
                    </button>
                );
            })}
            {filter.active.size > 0 && (
                <button type="button" onClick={filter.clear} className="ml-1 text-xs text-indigo-600 dark:text-indigo-400 hover:underline">
                    {strings.epic_filter_clear}
                </button>
            )}
        </div>
    );
}

function Pills({ current, urls, label }) {
    return (
        <div className="inline-flex rounded-md shadow-sm" role="group">
            {Object.entries(urls).map(([key, url], i, all) => (
                <Link
                    key={key}
                    href={url}
                    preserveScroll
                    className={[
                        'px-3 py-1.5 text-xs font-medium border border-gray-200 dark:border-gray-600',
                        i === 0 ? 'rounded-l-md' : '-ml-px',
                        i === all.length - 1 ? 'rounded-r-md' : '',
                        key === current
                            ? 'bg-indigo-600 border-indigo-600 text-white'
                            : 'bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700',
                    ].join(' ')}
                >
                    {label(key)}
                </Link>
            ))}
        </div>
    );
}

function SortHeader({ id, sort, onSort, children, title, narrow = false }) {
    const active = sort.key === id;
    return (
        <th className={`${narrow ? 'w-px px-[9px] text-center' : 'px-2'} py-2 font-medium whitespace-nowrap`} title={title}>
            <button type="button" onClick={() => onSort(id)} className={`uppercase tracking-wide ${active ? 'text-gray-900 dark:text-gray-100' : ''}`}>
                {children}{active ? (sort.dir === 'desc' ? ' ↓' : ' ↑') : ''}
            </button>
        </th>
    );
}

// „Christian Mietze“ → „CM“; ein einzelnes Wort (z. B. GitHub-Login) → die ersten zwei Zeichen.
function initials(name) {
    const words = (name ?? '').trim().split(/[\s._-]+/).filter(Boolean);
    if (words.length === 0) return '—';
    return (words.length === 1 ? words[0].slice(0, 2) : words[0][0] + words[words.length - 1][0]).toUpperCase();
}

// Zeilenhintergrund nach CI (wie git-colors): rot = fehlgeschlagene Steps, blau = läuft noch.
const CI_ROW = {
    failed: 'bg-red-50 hover:bg-red-100 dark:bg-red-900/20 dark:hover:bg-red-900/30',
    running: 'bg-blue-50 hover:bg-blue-100 dark:bg-blue-900/20 dark:hover:bg-blue-900/30',
};

function ConflictIcon({ strings }) {
    return (
        <span className="shrink-0 text-red-600 dark:text-red-400" title={strings.conflicting}>
            <svg viewBox="0 0 24 24" fill="currentColor" className="h-4 w-4" aria-hidden="true">
                <path fillRule="evenodd" d="M10.27 3.5a2 2 0 0 1 3.46 0l8.04 13.93A2 2 0 0 1 20.04 20.5H3.96a2 2 0 0 1-1.73-3.07L10.27 3.5zM12 9a1 1 0 0 0-1 1v4a1 1 0 1 0 2 0v-4a1 1 0 0 0-1-1zm0 9a1.25 1.25 0 1 0 0-2.5A1.25 1.25 0 0 0 12 18z" clipRule="evenodd" />
            </svg>
        </span>
    );
}

// Eine Zeile je PR; Nebeninfos (Repo, Dateien, Begründungen) stehen im Tooltip.
function Row({ pr, level, stack, canShare, strings }) {
    const review = pr.review;
    const now = useNow();
    const cell = 'px-2 py-1.5 whitespace-nowrap';
    // Spalten rechts vom Titel: nur so breit wie ihr Inhalt.
    const narrow = 'w-px px-[9px] py-1.5 whitespace-nowrap';
    const open = pr.state === 'OPEN';
    const ci = open ? CI_ROW[pr.ciState] : null;
    const failedChecks = open && pr.ciState === 'failed' ? pr.ciFailedChecks : [];
    return (
        <tr className={ci ?? 'hover:bg-gray-50 dark:hover:bg-gray-700/40'} title={ci ? strings[`ci_${pr.ciState}`] : undefined}>
            <td className={`${cell} max-w-xs`} style={level > 0 ? { paddingLeft: `calc(0.5rem + ${level * 30}px)` } : undefined}>
                <div className="flex items-start gap-2 min-w-0">
                    <div className="flex h-5 shrink-0 items-center gap-2">
                        {stack && <StackToggle stack={stack} strings={strings} />}
                        <CheckToggle pr={pr} strings={strings} />
                        {canShare && <ShareToggle pr={pr} strings={strings} />}
                        <a href={pr.githubUrl} target="_blank" rel="noreferrer" className="shrink-0 font-mono text-xs text-gray-500 dark:text-gray-400 hover:underline" title={`${pr.repository}#${pr.number}`}>{pr.number}</a>
                        <StackedIcon pr={pr} strings={strings} />
                        {open && pr.conflicting && <ConflictIcon strings={strings} />}
                    </div>
                    {/* Fehlgeschlagene Steps bündig unter dem Titel. */}
                    <div className="min-w-0 flex-1">
                        <div className="flex items-center gap-2 min-w-0">
                            <span title={pr.title} className="truncate font-medium text-gray-900 dark:text-gray-100">
                                <JiraTitle
                                    title={pr.title}
                                    task={pr.task}
                                    renderText={(text) => <Link href={pr.showUrl} className="hover:text-indigo-600 dark:hover:text-indigo-400">{text}</Link>}
                                />
                            </span>
                            <PoBadge count={pr.review?.poDecisions} strings={strings} />
                            {pr.state !== 'OPEN' && <StateBadge state={pr.state} strings={strings} />}
                            {pr.running && <RunningDot running={pr.running} strings={strings} />}
                            {pr.fixing && <FixingDot fixing={pr.fixing} strings={strings} />}
                            {/* Rote CI lässt sich auch ohne Review fixen (ps-review resolve). */}
                            {open && pr.ciState === 'failed' && (
                                <a
                                    href={resolveCommandHref(pr)}
                                    title={strings.resolve_conflict_hint}
                                    className="shrink-0 rounded bg-red-600 px-1.5 py-0.5 text-[11px] font-semibold text-white hover:bg-red-500"
                                >
                                    {strings.resolve_ci}
                                </a>
                            )}
                        </div>
                        {failedChecks.length > 0 && (
                            <small className="block truncate text-red-700 dark:text-red-400" title={failedChecks.join('\n')}>
                                {failedChecks.join(' · ')}
                            </small>
                        )}
                    </div>
                </div>
            </td>
            <td className={`${narrow} text-gray-700 dark:text-gray-300`} title={pr.author ?? undefined}>{initials(pr.author)}</td>
            <td className={`${narrow} text-right font-mono text-[11px] leading-tight`} title={`${pr.changedFiles} ${strings.files}`}>
                <div className="text-green-600 dark:text-green-400">+{pr.additions}</div>
                <div className="text-red-600 dark:text-red-400">−{pr.deletions}</div>
            </td>
            <td className={narrow}><ApprovalChips approvals={pr.approvals} unresolvedThreads={open ? pr.unresolvedThreads : 0} strings={strings} /></td>
            {review ? (
                <>
                    <td className={narrow}>
                        <span className="inline-flex items-center gap-1.5">
                            <DecisionIcon decision={review.decision} strings={strings} />
                            <ReviewStartLink pr={pr} strings={strings} />
                        </span>
                    </td>
                    <td className={narrow}><FindingCounts review={review} /></td>
                    <td className={narrow}><ScoreBar value={review.criticality} title={review.criticalityReason} tone="risk" /></td>
                    <td className={narrow}><ScoreBar value={review.aiReviewability} title={review.aiReviewabilityReason} tone="ai" /></td>
                    <td className={narrow}><ScoreBar value={review.poReviewLikelihood} title={review.poReviewLikelihoodReason} tone="po" /></td>
                    <td className={`${narrow} text-right font-mono text-xs text-gray-700 dark:text-gray-300`} title={strings.need_hint}>{Math.round(review.needScore / 100)}</td>
                    <td className={`${narrow} text-xs text-gray-500 dark:text-gray-400`} title={formatDate(review.reviewedAt)}>{formatRelative(review.reviewedAt, now, strings)}</td>
                </>
            ) : (
                <td colSpan={7} className={`${cell} text-xs text-gray-400 dark:text-gray-500`}>
                    <span className="inline-flex items-center gap-1.5">
                        <ReviewStartLink pr={pr} strings={strings} />
                        {pr.running ? '' : strings.not_reviewed}
                    </span>
                </td>
            )}
        </tr>
    );
}

// Pfeil zum Ein-/Ausklappen der gestapelten PRs; ohne Kinder nur Platzhalter, damit
// die Spalte bündig bleibt. Eingeklappt steht die Zahl der verborgenen PRs daneben.
function StackToggle({ stack, strings }) {
    if (stack.descendants === 0) return <span className="shrink-0 w-4" aria-hidden="true" />;
    return (
        <button
            type="button"
            onClick={stack.toggle}
            aria-expanded={!stack.collapsed}
            title={stack.collapsed ? strings.stack_expand : strings.stack_collapse}
            className="shrink-0 inline-flex items-center text-gray-400 hover:text-gray-700 dark:text-gray-500 dark:hover:text-gray-200"
        >
            <svg viewBox="0 0 20 20" fill="currentColor" className={`h-4 w-4 transition-transform ${stack.collapsed ? '' : 'rotate-90'}`} aria-hidden="true">
                <path fillRule="evenodd" d="M7.21 14.77a.75.75 0 01.02-1.06L11.168 10 7.23 6.29a.75.75 0 111.04-1.08l4.5 4.25a.75.75 0 010 1.08l-4.5 4.25a.75.75 0 01-1.06-.02z" clipRule="evenodd" />
            </svg>
            {stack.collapsed && <span className="ml-0.5 font-mono text-[11px]">+{stack.descendants}</span>}
        </button>
    );
}

// Manuell geprüft: grau = offen, grün = auf aktuellem Commit, gelb = seitdem neue Commits.
const CHECK_TONE = {
    none: 'text-gray-300 hover:text-gray-500 dark:text-gray-600 dark:hover:text-gray-400',
    done: 'text-green-600 hover:text-green-700 dark:text-green-400 dark:hover:text-green-300',
    outdated: 'text-amber-500 hover:text-amber-600 dark:text-amber-400 dark:hover:text-amber-300',
};

function CheckToggle({ pr, strings }) {
    const toggle = () => router.post(pr.checkUrl, {}, { preserveScroll: true, preserveState: true });
    return (
        <button
            type="button"
            onClick={toggle}
            title={strings[`check_${pr.check}`]}
            aria-pressed={pr.check === 'done'}
            className={`shrink-0 inline-flex h-5 w-5 items-center justify-center rounded ${CHECK_TONE[pr.check]}`}
        >
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" className="h-4 w-4" aria-hidden="true">
                <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z" />
                <circle cx="12" cy="12" r="3" />
                {pr.check !== 'none' && <path d="M15.5 19.5l2 2 4.5-4.5" strokeWidth="2.5" />}
            </svg>
        </button>
    );
}

// Eigenen PR als „Shared Review“ für die Organisation markieren / aufheben.
function ShareToggle({ pr, strings }) {
    const toggle = () => router.post(pr.shareUrl, {}, { preserveScroll: true, preserveState: true });
    return (
        <button
            type="button"
            onClick={toggle}
            title={pr.shared ? strings.share_on : strings.share_off}
            aria-pressed={pr.shared}
            className={`shrink-0 inline-flex h-5 w-5 items-center justify-center rounded ${pr.shared
                ? 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/50 dark:text-indigo-300'
                : 'text-gray-300 hover:text-gray-500 dark:text-gray-600 dark:hover:text-gray-400'}`}
        >
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" className="h-3.5 w-3.5" aria-hidden="true">
                <circle cx="18" cy="5" r="3" /><circle cx="6" cy="12" r="3" /><circle cx="18" cy="19" r="3" />
                <path d="M8.59 13.51l6.83 3.98M15.41 6.51l-6.82 3.98" />
            </svg>
        </button>
    );
}

PullRequestsIndex.layout = AppShell;
