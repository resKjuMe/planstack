import React, { useEffect, useMemo, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import AppShell from '../AppShell.jsx';
import { useNow } from '../../board/useNow.js';
import Flash from '../components/Flash.jsx';
import StatusToast from '../components/StatusToast.jsx';
import PageBands from '../components/PageBands.jsx';
import { ApprovalChips, ColumnIcon, StackedIcon, DecisionIcon, PostedMark, FindingCounts, JiraTitle, jiraKeysOf, PoBadge, FixingDot, RunningDot, ScoreBar, StateBadge, formatDate, formatRelative, ReviewStartLink, resolveCommandHref, useJiraAssignees, useJiraEpics, useJiraSummaries, usePullRequestLiveReload } from '../components/PullRequestParts.jsx';

// Eigene Pull Requests aus ps-review. Filter (Status, Rolle) laufen über den
// Server, Aufteilung und Sortierung clientseitig. Gruppen: laufende Reviews und Fixe, was
// ein Review braucht (keins, oder seit dem letzten gepusht), empfohlene, aber
// noch nicht von mir approvte, Reviewtes, schon ausreichend Approvtes – abschaltbar,
// am Nutzer gespeichert. Default ist der Titel; gestapelte PRs hängen dann
// eingerückt unter ihrem Parent und sind einklappbar.

const byTitle = (a, b) => (a.displayTitle ?? '').localeCompare(b.displayTitle ?? '', undefined, { numeric: true, sensitivity: 'base' });

const SORTS = {
    title: (pr) => (pr.displayTitle ?? '').toLowerCase(),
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

const NO_VALUE = '__none';
const JIRA_TITLES_KEY = 'pull-requests:jira-titles';

// Titel aus dem ersten Jira-Ticket mit bekanntem Titel; der Planstack-Task
// bleibt vorn, damit JiraTitle seine Pill rendert. Sonst der PR-Titel.
function jiraTitleOf(pr, summaries) {
    const key = jiraKeysOf(pr).find((k) => summaries[k]);
    if (!key) return null;
    const task = pr.task && (pr.title ?? '').trimStart().startsWith(pr.task.key) ? `${pr.task.key} ` : '';
    return `${task}${key} ${summaries[key]}`;
}

// PR- oder Jira-Titel anzeigen, je Browser gemerkt.
function useJiraTitles(pullRequests) {
    const summaries = useJiraSummaries();
    const [enabled, setEnabled] = useState(() => {
        try {
            return localStorage.getItem(JIRA_TITLES_KEY) === '1';
        } catch {
            return false;
        }
    });
    useEffect(() => {
        try {
            localStorage.setItem(JIRA_TITLES_KEY, enabled ? '1' : '0');
        } catch {
            /* Privatmodus / Quota */
        }
    }, [enabled]);
    const available = useMemo(() => pullRequests.some((pr) => jiraTitleOf(pr, summaries)), [pullRequests, summaries]);
    const titled = useMemo(() => pullRequests.map((pr) => ({
        ...pr,
        displayTitle: (enabled && jiraTitleOf(pr, summaries)) || pr.title,
    })), [pullRequests, summaries, enabled]);
    return { available, enabled, toggle: () => setEnabled((on) => !on), pullRequests: titled };
}

// Filter-Chips je Facette (Epic und Assignee vom Userscript planstack-jira-status).
// Innerhalb einer Facette ODER, zwischen Facetten UND. Die Anzahl zählt unter
// den übrigen Filtern; gewählte Werte, die in der Liste fehlen, filtern nicht.
const FACETS = ['epic', 'author', 'assignee'];
const FACETS_WITH_NONE = ['epic', 'assignee'];

const uniqueByKey = (values) => [...new Map(values.map((v) => [v.key, v])).values()];
const byName = (a, b) => a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' });

function useFacetFilters(pullRequests, universe = pullRequests) {
    const jiraEpics = useJiraEpics();
    const jiraAssignees = useJiraAssignees();
    const selection = {
        epic: useStoredSet('pull-requests:epics'),
        author: useStoredSet('pull-requests:authors'),
        assignee: useStoredSet('pull-requests:assignees'),
    };
    const values = useMemo(() => {
        const of = (fn) => new Map(universe.map((pr) => [pr.id, uniqueByKey(fn(pr))]));
        return {
            epic: of((pr) => jiraKeysOf(pr).map((key) => jiraEpics[key]).filter(Boolean)),
            author: of((pr) => (pr.author ? [{ key: pr.author, name: pr.author }] : [])),
            assignee: of((pr) => jiraKeysOf(pr).map((key) => jiraAssignees[key]).filter(Boolean).map((name) => ({ key: name, name }))),
        };
    }, [universe, jiraEpics, jiraAssignees]);

    const all = Object.fromEntries(FACETS.map((facet) => {
        const found = uniqueByKey([...values[facet].values()].flat()).sort(byName);
        const none = FACETS_WITH_NONE.includes(facet) && [...values[facet].values()].some((v) => v.length === 0);
        return [facet, found.length === 0 ? [] : none ? [...found, { key: NO_VALUE, name: null }] : found];
    }));
    const active = Object.fromEntries(FACETS.map((facet) => {
        const keys = new Set(all[facet].map((chip) => chip.key));
        return [facet, new Set([...selection[facet][0]].filter((key) => keys.has(key)))];
    }));
    const matches = (facet, pr) => {
        if (active[facet].size === 0) return true;
        const own = values[facet].get(pr.id);
        return own.length === 0 ? active[facet].has(NO_VALUE) : own.some((v) => active[facet].has(v.key));
    };
    const facets = FACETS.map((facet) => {
        const base = pullRequests.filter((pr) => FACETS.every((other) => other === facet || matches(other, pr)));
        const count = (key) => base.filter((pr) => {
            const own = values[facet].get(pr.id);
            return key === NO_VALUE ? own.length === 0 : own.some((v) => v.key === key);
        }).length;
        return {
            id: facet,
            chips: all[facet].map((chip) => ({ ...chip, count: count(chip.key) })),
            active: active[facet],
            toggle: selection[facet][1],
            clear: selection[facet][2],
        };
    }).filter((facet) => facet.chips.length > 1 || facet.active.size > 0);
    const visible = pullRequests.filter((pr) => FACETS.every((facet) => matches(facet, pr)));
    const anyActive = FACETS.some((facet) => active[facet].size > 0);
    const clearAll = () => FACETS.forEach((facet) => selection[facet][2]());
    return { facets, visible, anyActive, clearAll };
}

// Fokus: markierte PR-IDs je Browser, bleiben über Tageswechsel erhalten.
// Neu hinzugekommene offene PRs (reviewt / eigene) werden je Rolle vorgeschlagen.
const FOCUS_KEY = 'pull-requests:focus';
const FOCUS_ONLY_KEY = 'pull-requests:focus-only';
const FOCUS_NEW_KEY = 'pull-requests:focus-new';
const SUGGEST_ROLES = ['reviewed', 'authored'];

function readStored(key, fallback) {
    try {
        return JSON.parse(localStorage.getItem(key) ?? 'null') ?? fallback;
    } catch {
        return fallback;
    }
}

function writeStored(key, value) {
    try {
        localStorage.setItem(key, JSON.stringify(value));
    } catch {
        /* Privatmodus / Quota */
    }
}

function useFocus(pullRequests, filters) {
    const [ids, setIds] = useState(() => new Set(readStored(FOCUS_KEY, {}).ids ?? []));
    const [only, setOnly] = useState(() => readStored(FOCUS_ONLY_KEY, 0) === 1);
    const tracked = SUGGEST_ROLES.includes(filters.role) && filters.state === 'open' && !filters.hidden;
    const newKey = `${FOCUS_NEW_KEY}:${filters.role}`;
    const [suggested, setSuggested] = useState(() => new Set(tracked ? readStored(newKey, {}).suggested ?? [] : []));
    useEffect(() => {
        writeStored(FOCUS_KEY, { ids: [...ids] });
        writeStored(FOCUS_ONLY_KEY, only ? 1 : 0);
    }, [ids, only]);
    // Beim ersten Besuch einer Rolle gilt alles als bekannt, sonst wäre alles neu.
    useEffect(() => {
        if (!tracked) {
            setSuggested(new Set());
            return;
        }
        const current = pullRequests.map((pr) => pr.id);
        const stored = readStored(newKey, null);
        const known = new Set(stored?.known ?? current);
        const next = new Set([
            ...(stored?.suggested ?? []).filter((id) => current.includes(id)),
            ...current.filter((id) => !known.has(id)),
        ].filter((id) => !ids.has(id)));
        writeStored(newKey, { known: current, suggested: [...next] });
        setSuggested(next);
    }, [tracked, newKey, pullRequests.map((pr) => pr.id).join(',')]);
    const updateSuggested = (change) => setSuggested((current) => {
        const next = change(new Set(current));
        if (tracked) writeStored(newKey, { ...readStored(newKey, {}), suggested: [...next] });
        return next;
    });
    const dismiss = (id) => updateSuggested((next) => {
        next.delete(id);
        return next;
    });
    const toggle = (id) => {
        dismiss(id);
        setIds((current) => {
            const next = new Set(current);
            if (!next.delete(id)) next.add(id);
            return next;
        });
    };
    const inList = pullRequests.filter((pr) => ids.has(pr.id));
    const proposals = pullRequests.filter((pr) => suggested.has(pr.id) && !ids.has(pr.id));
    return {
        ids,
        only,
        suggested,
        count: inList.length,
        suggestedCount: proposals.length,
        scope: only ? pullRequests.filter((pr) => ids.has(pr.id) || suggested.has(pr.id)) : pullRequests,
        toggle,
        dismiss,
        acceptAll: () => {
            setIds((current) => new Set([...current, ...proposals.map((pr) => pr.id)]));
            updateSuggested(() => new Set());
        },
        dismissAll: () => updateSuggested(() => new Set()),
        toggleOnly: () => setOnly((on) => !on),
        clear: () => {
            setIds(new Set());
            setOnly(false);
        },
    };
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
    const jiraTitles = useJiraTitles(pullRequests);
    const focus = useFocus(jiraTitles.pullRequests, filters);
    const facetFilters = useFacetFilters(focus.scope, jiraTitles.pullRequests);
    const shown = facetFilters.visible;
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
                            <Pills current={filters.role} urls={filterUrls.role} label={(r) => strings[`role_${r}`]} count={pullRequests.length} />
                            <Pills current={filters.state} urls={filterUrls.state} label={(s) => <StateIcon state={s} />} hint={(s) => strings[`state_${s}`]} />
                            <button
                                type="button"
                                onClick={focus.toggleOnly}
                                aria-pressed={focus.only}
                                title={strings.focus_today_hint}
                                className={`inline-flex items-center gap-1.5 rounded-md py-1.5 pl-3 pr-1.5 text-xs font-medium border shadow-sm ${focus.only
                                    ? 'bg-indigo-600 border-indigo-600 text-white hover:bg-indigo-700'
                                    : 'bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-300 border-gray-200 dark:border-gray-600 hover:bg-gray-50 dark:hover:bg-gray-700'}`}
                            >
                                <FocusIcon filled className="h-3.5 w-3.5" />
                                {strings.focus_today}
                                <CountBadge count={focus.count} />
                                {focus.suggestedCount > 0 && (
                                    <span title={strings.focus_suggested_hint.replace(':count', focus.suggestedCount)} className="rounded-md bg-amber-400 px-1.5 text-[10px] font-semibold leading-4 text-amber-950">+{focus.suggestedCount}</span>
                                )}
                            </button>
                            {(hiddenCount > 0 || filters.hidden) && (
                                <Link
                                    href={filterUrls.hidden}
                                    preserveScroll
                                    aria-pressed={filters.hidden}
                                    title={`${strings.hidden_filter}: ${strings.hidden_filter_hint}`}
                                    aria-label={strings.hidden_filter}
                                    className={`inline-flex items-center gap-1.5 rounded-md py-1.5 pl-2.5 pr-1.5 text-xs font-medium border shadow-sm ${filters.hidden
                                        ? 'bg-indigo-600 border-indigo-600 text-white hover:bg-indigo-700'
                                        : 'bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-300 border-gray-200 dark:border-gray-600 hover:bg-gray-50 dark:hover:bg-gray-700'}`}
                                >
                                    <svg className="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                                        <path d="M17.94 17.94A10.07 10.07 0 0112 20c-7 0-11-8-11-8a18.45 18.45 0 015.06-5.94M9.9 4.24A9.12 9.12 0 0112 4c7 0 11 8 11 8a18.5 18.5 0 01-2.16 3.19M14.12 14.12a3 3 0 11-4.24-4.24M1 1l22 22" />
                                    </svg>
                                    <CountBadge count={hiddenCount} />
                                </Link>
                            )}
                            {jiraTitles.available && (
                                <button
                                    type="button"
                                    onClick={jiraTitles.toggle}
                                    aria-pressed={jiraTitles.enabled}
                                    title={strings.jira_titles_hint}
                                    className={`inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-medium border shadow-sm ${jiraTitles.enabled
                                        ? 'bg-indigo-600 border-indigo-600 text-white hover:bg-indigo-700'
                                        : 'bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-300 border-gray-200 dark:border-gray-600 hover:bg-gray-50 dark:hover:bg-gray-700'}`}
                                >
                                    <svg className="h-3.5 w-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                                        <path d="M17 3l4 4-4 4M21 7H9M7 21l-4-4 4-4M3 17h12" />
                                    </svg>
                                    {strings.jira_titles}
                                </button>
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
                        {facetFilters.facets.length > 0 && <FacetFilters facets={facetFilters.facets} strings={strings} />}
                        <div className="bg-white dark:bg-gray-800 rounded-lg shadow overflow-x-auto">
                            {(facetFilters.facets.length > 0 || focus.only) && (
                                <FilterResult shown={shown.length} total={focus.scope.length} filter={facetFilters} focus={focus} strings={strings} />
                            )}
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
                                                focus={{ on: focus.ids.has(pr.id), suggested: focus.only && focus.suggested.has(pr.id) && !focus.ids.has(pr.id), toggle: () => focus.toggle(pr.id), dismiss: () => focus.dismiss(pr.id) }}
                                                strings={strings}
                                            />
                                        ))}
                                    </tbody>
                                ))}
                            </table>
                            {shown.length === 0 && (
                                <p className="px-3 py-8 text-center text-sm text-gray-500 dark:text-gray-400">
                                    {!focus.only ? strings.filter_empty : focus.count + focus.suggestedCount === 0 ? strings.focus_empty : strings.focus_empty_filtered}
                                </p>
                            )}
                        </div>
                        </>
                    )}
                </div>
            </div>
        </>
    );
}

// Eigene Card über der Tabelle, je Facette eine Zeile.
function FacetFilters({ facets, strings }) {
    return (
        <section aria-label={strings.filters} className="mb-3 divide-y divide-gray-200 rounded-lg bg-white shadow dark:divide-gray-700 dark:bg-gray-800">
            {facets.map((facet) => <FacetChips key={facet.id} facet={facet} strings={strings} />)}
        </section>
    );
}

function FacetChips({ facet, strings }) {
    const labelId = `facet-label-${facet.id}`;
    return (
        <div className="flex items-start gap-3 px-3 py-2">
            <span id={labelId} className="w-[76px] shrink-0 text-[11px] font-semibold uppercase leading-7 tracking-wider text-gray-500 dark:text-gray-400">
                {strings[`${facet.id}_filter`]}
            </span>
            <div role="group" aria-labelledby={labelId} className="flex min-w-0 flex-1 flex-wrap gap-1">
                {facet.chips.map((chip) => {
                    const on = facet.active.has(chip.key);
                    const none = chip.key === NO_VALUE;
                    return (
                        <button
                            key={chip.key}
                            type="button"
                            onClick={() => facet.toggle(chip.key)}
                            aria-pressed={on}
                            title={none ? strings[`${facet.id}_none_hint`] : facet.id === 'epic' ? `${chip.key} · ${chip.name}` : chip.name}
                            className={[
                                'inline-flex max-w-[260px] items-center gap-1.5 rounded-md py-[5px] pl-2 pr-1.5 text-xs font-medium leading-[18px] transition',
                                'focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 focus-visible:ring-offset-1 dark:focus-visible:ring-offset-gray-800',
                                on
                                    ? 'bg-indigo-600 text-white hover:bg-indigo-500'
                                    : 'bg-gray-100 text-gray-800 hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-200 dark:hover:bg-gray-600',
                                chip.count === 0 && !on ? 'opacity-[.45]' : '',
                            ].join(' ')}
                        >
                            <span className="truncate">{none ? strings[`${facet.id}_none`] : chip.name}</span>
                            <span className="shrink-0 rounded-sm bg-gray-200 px-1.5 text-[10px] font-semibold leading-4 tabular-nums text-gray-700 dark:bg-gray-600 dark:text-gray-200">{chip.count}</span>
                        </button>
                    );
                })}
            </div>
            <button
                type="button"
                onClick={facet.clear}
                className={`shrink-0 text-xs leading-7 text-indigo-600 hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 dark:text-indigo-300 ${facet.active.size > 0 ? '' : 'invisible'}`}
            >
                {strings.filter_reset}
            </button>
        </div>
    );
}

// Trefferzeile oben in der Tabellen-Card.
function FilterResult({ shown, total, filter, focus, strings }) {
    const link = 'text-indigo-600 hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 dark:text-indigo-300';
    return (
        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-gray-200 px-3 py-2.5 text-xs dark:border-gray-700">
            <span className="text-gray-600 dark:text-gray-300">
                <strong className="font-semibold text-gray-900 dark:text-gray-100">{shown}</strong> {(focus.only ? strings.focus_result_of : strings.filter_result_of).replace(':total', total)}
            </span>
            <div className="ml-auto flex flex-wrap gap-4">
                {focus.only && focus.suggestedCount > 0 && (
                    <>
                        <button type="button" onClick={focus.acceptAll} className={link}>{strings.focus_suggested_accept_all.replace(':count', focus.suggestedCount)}</button>
                        <button type="button" onClick={focus.dismissAll} className={link}>{strings.focus_suggested_dismiss_all}</button>
                    </>
                )}
                {focus.only && focus.count > 0 && (
                    <button type="button" onClick={focus.clear} className={link}>{strings.focus_clear}</button>
                )}
                {filter.anyActive && (
                    <button type="button" onClick={filter.clearAll} className={link}>{strings.filter_reset_all}</button>
                )}
            </div>
        </div>
    );
}

// Zielscheibe; gefüllt = im Fokus.
function FocusIcon({ filled, className }) {
    return (
        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" strokeWidth="1.5" className={className} aria-hidden="true">
            <circle cx="8" cy="8" r="6.25" />
            <circle cx="8" cy="8" r="2.5" fill={filled ? 'currentColor' : 'none'} />
        </svg>
    );
}

// Feather-Icons (MIT) für die Status-Filter.
const STATE_ICONS = {
    open: <><circle cx="18" cy="18" r="3" /><circle cx="6" cy="6" r="3" /><path d="M13 6h3a2 2 0 0 1 2 2v7M6 9v12" /></>,
    merged: <><circle cx="18" cy="18" r="3" /><circle cx="6" cy="6" r="3" /><path d="M6 21V9a9 9 0 0 0 9 9" /></>,
    closed: <><circle cx="18" cy="18" r="3" /><circle cx="6" cy="6" r="3" /><path d="M6 9v12M15 4l6 6M21 4l-6 6" /></>,
    all: <path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01" />,
};

function StateIcon({ state }) {
    return (
        <svg className="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
            {STATE_ICONS[state]}
        </svg>
    );
}

// Anzahl im Knopf; rechts so viel Abstand wie oben und unten.
function CountBadge({ count }) {
    return <span className="rounded-md bg-gray-200 px-1.5 text-[10px] font-semibold leading-4 text-gray-700 dark:bg-gray-600 dark:text-gray-200">{count}</span>;
}

// `count` steht als Badge im aktiven Reiter, `hint` macht Icon-Reiter mit Tooltip.
function Pills({ current, urls, label, hint, count = null }) {
    return (
        <div className="inline-flex rounded-md shadow-sm" role="group">
            {Object.entries(urls).map(([key, url], i, all) => (
                <Link
                    key={key}
                    href={url}
                    preserveScroll
                    title={hint?.(key)}
                    aria-label={hint?.(key)}
                    className={[
                        hint ? 'inline-flex items-center px-2.5 py-1.5'
                            : count !== null && key === current ? 'inline-flex items-center gap-1.5 py-1.5 pl-3 pr-1.5 text-xs font-medium'
                                : 'px-3 py-1.5 text-xs font-medium',
                        'border border-gray-200 dark:border-gray-600',
                        i === 0 ? 'rounded-l-md' : '-ml-px',
                        i === all.length - 1 ? 'rounded-r-md' : '',
                        key === current
                            ? 'bg-indigo-600 border-indigo-600 text-white'
                            : 'bg-white dark:bg-gray-800 text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700',
                    ].join(' ')}
                >
                    {label(key)}
                    {count !== null && key === current && <CountBadge count={count} />}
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
function Row({ pr, level, stack, canShare, focus, strings }) {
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
                        <FocusToggle pr={pr} focus={focus} strings={strings} />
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
                                    title={pr.displayTitle}
                                    task={pr.task}
                                    renderText={(text) => <Link href={pr.showUrl} className="hover:text-indigo-600 dark:hover:text-indigo-400">{text}</Link>}
                                />
                            </span>
                            {focus.suggested && <SuggestedBadge onDismiss={focus.dismiss} strings={strings} />}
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
            <td className={`${narrow} text-gray-700 dark:text-gray-300`} title={pr.author ?? undefined}>
                {pr.avatar
                    ? <img src={pr.avatar} alt={pr.author ?? ''} className="mx-auto h-5 w-5 max-w-none rounded-full object-cover ring-1 ring-gray-200 dark:ring-gray-600" loading="lazy" />
                    : initials(pr.author)}
            </td>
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
                            <PostedMark posts={review.posts} strings={strings} />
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
// Ampel für markierte PRs. Eigene: blockiert → rot, aktuelles Review mit
// Befunden → blau, ohne Befunde und Approve empfohlen → grün.
// Fremde: mein aktuelles Review gepostet → grün, nur reviewt → blau.
const FOCUS_TONE = {
    blocked: 'bg-red-100 text-red-600 dark:bg-red-900/50 dark:text-red-300',
    findings: 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/50 dark:text-indigo-300',
    approve: 'bg-green-100 text-green-700 dark:bg-green-900/50 dark:text-green-300',
    neutral: 'bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300',
};

function focusTone(pr) {
    const review = pr.review;
    const current = review && review.status === 'finished' && !review.stale;
    if (!pr.mine.isAuthor) {
        if (!current || pr.running || !pr.mine.isReviewer) return 'neutral';
        return review.posts.length > 0 ? 'approve' : 'findings';
    }
    if (pr.state === 'OPEN' && (pr.conflicting || pr.ciState === 'failed' || pr.approvals.changesRequested > 0)) return 'blocked';
    if (!current) return 'neutral';
    if (review.findings > 0) return 'findings';
    return review.decision === 'APPROVE' ? 'approve' : 'neutral';
}

// Fremder PR, von mir reviewt, aber die Review-Iteration steht nicht am PR;
// läuft schon ein neues Review, ist die alte Iteration überholt.
const unposted = (pr) => pr.state === 'OPEN' && !pr.running && !pr.mine.isAuthor && pr.mine.isReviewer
    && pr.review?.status === 'finished' && pr.review.posts.length === 0;

function FocusToggle({ pr, focus, strings }) {
    const warn = unposted(pr);
    const label = focus.on ? strings.focus_on : strings.focus_off;
    return (
        <button
            type="button"
            onClick={focus.toggle}
            title={warn ? `${label}\n${strings.not_posted}` : label}
            aria-label={warn ? `${label} – ${strings.not_posted}` : label}
            aria-pressed={focus.on}
            className={`relative shrink-0 inline-flex h-5 w-5 items-center justify-center rounded ${warn ? 'ring-2 ring-amber-400' : ''} ${focus.on
                ? FOCUS_TONE[focusTone(pr)]
                : 'text-gray-300 hover:text-gray-500 dark:text-gray-600 dark:hover:text-gray-400'}`}
        >
            <FocusIcon filled={focus.on} className="h-4 w-4" />
            {warn && (
                <span className="pointer-events-none absolute -bottom-1 -right-1 h-2.5 w-2.5" aria-hidden="true">
                    <span className="absolute inset-0 animate-ping rounded-full bg-amber-500 opacity-75" />
                    <span className="absolute inset-0 rounded-full bg-amber-500" />
                </span>
            )}
        </button>
    );
}

// Neu hinzugekommener PR in der Fokusansicht; übernehmen über das Ziel-Symbol.
function SuggestedBadge({ onDismiss, strings }) {
    return (
        <span title={strings.focus_suggested_row_hint} className="inline-flex shrink-0 items-center gap-0.5 rounded bg-amber-100 pl-1.5 text-[11px] font-semibold text-amber-800 dark:bg-amber-900/50 dark:text-amber-200">
            {strings.focus_suggested}
            <button type="button" onClick={onDismiss} title={strings.focus_suggested_dismiss} aria-label={strings.focus_suggested_dismiss} className="rounded px-1 hover:bg-amber-200 dark:hover:bg-amber-800">×</button>
        </span>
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
