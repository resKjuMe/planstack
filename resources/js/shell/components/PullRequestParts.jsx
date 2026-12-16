import React, { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { onEntityChanged, onReconnected } from '../../data/liveRefresh.js';

// Gemeinsame Bausteine der Pull-Request-Seiten (Liste + Detail).

/**
 * Lädt die Props `only` neu, sobald sich ein PR (oder dessen Review/Freigabe)
 * ändert — mit `pullRequestId` nur bei diesem PR. Kurz entprellt, weil ein
 * Sync viele PRs auf einmal meldet.
 */
export function usePullRequestLiveReload(only, pullRequestId = null) {
    const key = only.join(',');
    useEffect(() => {
        let timer = null;
        const reload = () => {
            clearTimeout(timer);
            timer = setTimeout(() => router.reload({ only: key.split(',') }), 500);
        };
        const offEntity = onEntityChanged((detail) => {
            if (detail?.entity !== 'pull-request') return;
            if (pullRequestId !== null && detail.id !== pullRequestId) return;
            reload();
        });
        const offReconnect = onReconnected(reload);
        return () => {
            clearTimeout(timer);
            offEntity();
            offReconnect();
        };
    }, [key, pullRequestId]);
}

export function formatDate(iso) {
    if (!iso) return '—';
    return new Date(iso).toLocaleString(undefined, { dateStyle: 'short', timeStyle: 'short' });
}

export function DecisionBadge({ decision, strings }) {
    const approve = decision === 'APPROVE';
    return (
        <span className={`inline-flex items-center rounded px-2 py-0.5 text-xs font-medium ${approve
            ? 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300'
            : 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300'}`}
        >
            {strings[`decision_${decision}`] ?? decision}
        </span>
    );
}

// Am PR gepostete Stände einer Review-Iteration (neueste zuerst): Kontext für den Tooltip.
export function postedDetails(posts, strings) {
    const post = posts[0];
    const sha = (value) => value?.slice(0, 7);
    return [
        strings.posted_at.replace(':date', formatDate(post.postedAt)) + (post.by ? ` · ${post.by}` : ''),
        [
            strings[`posted_source_${post.source}`],
            post.kind === 'comment' ? strings.posted_kind_comment : strings[`posted_event_${post.event}`],
            post.inlineComments > 0 && strings.posted_inline.replace(':n', post.inlineComments),
        ].filter(Boolean).join(' · '),
        strings.posted_iteration.replace(':id', post.reviewId).replace(':sha', sha(post.reviewCommitSha) ?? '—'),
        post.otherCommit && strings.posted_other_commit.replace(':sha', sha(post.commitSha)),
        post.stale && strings.posted_stale,
        posts.length > 1 && strings.posted_times.replace(':n', posts.length),
    ].filter(Boolean).join('\n');
}

export function PostedIcon({ className = 'h-3.5 w-3.5' }) {
    return (
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" className={className} aria-hidden="true">
            <path d="M22 2L11 13M22 2l-7 20-4-9-9-4 20-7z" />
        </svg>
    );
}

// Markierung „am PR gepostet“; amber, wenn seitdem gepusht wurde.
export function PostedMark({ posts, strings }) {
    if (!posts?.length) return null;
    const post = posts[0];
    const tone = post.stale ? 'text-amber-500 hover:text-amber-600 dark:text-amber-400' : 'text-gray-400 hover:text-gray-600 dark:text-gray-500 dark:hover:text-gray-300';
    const icon = <PostedIcon />;
    const title = postedDetails(posts, strings);
    return post.url
        ? <a href={post.url} target="_blank" rel="noopener noreferrer" title={title} aria-label={strings.posted} className={`inline-flex ${tone}`}>{icon}</a>
        : <span title={title} aria-label={strings.posted} className={`inline-flex ${tone}`}>{icon}</span>;
}

// Gestapelter PR (Ziel ist nicht main); dasselbe Icon wie der Stacked-Marker im Board.
export function StackedIcon({ pr, strings, className = 'h-3.5 w-3.5' }) {
    if (pr.targetBranch === 'main') return null;
    return (
        <span title={strings.stacked_on.replace(':branch', pr.targetBranch)} className="inline-flex shrink-0 text-indigo-500 dark:text-indigo-400 align-[-0.125em] mr-1">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" className={className} aria-hidden="true">
                <path d="M12.83 2.18a2 2 0 0 0-1.66 0L2.6 6.08a1 1 0 0 0 0 1.83l8.58 3.91a2 2 0 0 0 1.66 0l8.58-3.9a1 1 0 0 0 0-1.84z" />
                <path d="M2 12a1 1 0 0 0 .58.91l8.6 3.91a2 2 0 0 0 1.65 0l8.58-3.9A1 1 0 0 0 22 12" />
                <path d="M2 17a1 1 0 0 0 .58.91l8.6 3.91a2 2 0 0 0 1.65 0l8.58-3.9A1 1 0 0 0 22 17" />
            </svg>
        </span>
    );
}

// „vor 3 min“; ab einer Woche das Datum.
export function formatRelative(iso, now, strings) {
    if (!iso) return '—';
    const minutes = Math.max(0, Math.floor((now - new Date(iso)) / 60000));
    if (minutes < 1) return strings.just_now;
    if (minutes < 60) return strings.ago_minutes.replace(':n', minutes);
    if (minutes < 24 * 60) return strings.ago_hours.replace(':n', Math.floor(minutes / 60));
    if (minutes < 7 * 24 * 60) return strings.ago_days.replace(':n', Math.floor(minutes / (24 * 60)));
    return formatDate(iso);
}

const COLUMN_ICONS = {
    // Waage: Empfehlung des Reviews
    decision: <><path d="M12 3v18M7 21h10M5 7h14" /><path d="M5 7l-3 7a3 3 0 0 0 6 0zM19 7l-3 7a3 3 0 0 0 6 0z" /></>,
    // Käfer: Befunde (kritisch / wichtig / Hinweis)
    findings: <><rect x="8" y="6" width="8" height="14" rx="4" /><path d="M9 3l1.5 3M15 3l-1.5 3M8 11H4M20 11h-4M8 16H4.5M19.5 16H16M12 11v9" /></>,
    // Flamme: Risiko der Änderung
    criticality: <path d="M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.07-2.14-.22-4.05 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.15.43-2.29 1-3a2.5 2.5 0 0 0 2.5 2.5z" />,
    // Funken: KI-Prüfbarkeit
    aiReviewability: <><path d="M9.94 15.5a2 2 0 0 0-1.44-1.44l-6.13-1.58a.5.5 0 0 1 0-.96l6.13-1.58a2 2 0 0 0 1.44-1.44l1.58-6.13a.5.5 0 0 1 .96 0l1.58 6.13a2 2 0 0 0 1.44 1.44l6.13 1.58a.5.5 0 0 1 0 .96l-6.13 1.58a2 2 0 0 0-1.44 1.44l-1.58 6.13a.5.5 0 0 1-.96 0z" /><path d="M20 3v4M22 5h-4" /></>,
    // Auge: PO will den PR vor dem GoLive sehen
    poReviewLikelihood: <><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z" /><circle cx="12" cy="12" r="3" /></>,
    // Plus/Minus: Umfang (Zeilen)
    size: <path d="M12 3v8M8 7h8M8 19h8" />,
    // Person mit Haken: Freigaben
    approvals: <><circle cx="9" cy="8" r="4" /><path d="M2 21a7 7 0 0 1 14 0M16 11l2 2l4 -4" /></>,
    // Stift: Autor
    author: <><path d="M12 20h9" /><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4z" /></>,
    // Person: menschliches Review nötig
    need: <><circle cx="12" cy="8" r="4" /><path d="M4 21a8 8 0 0 1 16 0" /></>,
    // Uhr: Zeitpunkt des Reviews
    reviewedAt: <><circle cx="12" cy="12" r="9" /><path d="M12 7v5l3 2" /></>,
};

export function ColumnIcon({ name }) {
    return (
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" className="inline h-4 w-4" aria-hidden="true">
            {COLUMN_ICONS[name]}
        </svg>
    );
}

// Kompakt für die Liste: Haken bzw. Kreuz, der Text im Tooltip.
export function DecisionIcon({ decision, strings }) {
    const approve = decision === 'APPROVE';
    return (
        <span
            title={strings[`decision_${decision}`] ?? decision}
            className={`inline-flex h-5 w-5 items-center justify-center rounded-full ${approve
                ? 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300'
                : 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300'}`}
        >
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="3" strokeLinecap="round" strokeLinejoin="round" className="h-3 w-3" aria-hidden="true">
                {approve ? <path d="M5 12l5 5l10 -10" /> : <path d="M18 6L6 18M6 6l12 12" />}
            </svg>
        </span>
    );
}

// Startet über den lokalen claudetask:-Handler eine PowerShell mit Claude und
// ps-review für diesen PR (Einrichtung: /claudetask/setup).
export function reviewCommandHref(pr) {
    return `claudetask:${encodeURIComponent(`/ps-review ${pr.githubUrl}`)}`;
}

// Fix-Lauf: ps-review holt die Entscheidungen aus dem Fix-Dialog ab.
export function fixCommandHref(pr) {
    return `claudetask:${encodeURIComponent(`/ps-review fix ${pr.githubUrl}`)}`;
}

// Konflikt-Lauf: Merge-Konflikt, rote CI und offene Kommentare beheben, pushen, neu reviewen.
export function resolveCommandHref(pr) {
    return `claudetask:${encodeURIComponent(`/ps-review resolve ${pr.githubUrl}`)}`;
}

// Übernahme einer fremden Changes-Requested-Review als ps-review mit Befunden.
export function convertCommandHref(pr, login) {
    return `claudetask:${encodeURIComponent(`/ps-review convert ${pr.githubUrl} --from ${login}`)}`;
}

// Skill-Update: Claude vergleicht die lokale Version mit der API und überschreibt nur bei Abweichung.
// Ohne doppelte Anführungszeichen, weil der Handler den Prompt als PowerShell-Argument übergibt.
export function skillUpdateCommandHref() {
    const dir = '~/.claude/skills/ps-review';
    const prompt = `Prüfe, ob der ps-review-Skill in ${dir} aktuell ist: Lies base_url und token aus ${dir}/config.json (fehlt sie: ~/.claude/skills/planstack/config.json). `
        + 'Rufe GET <base_url>/skill/ps-review mit Header Authorization: Bearer <token> auf und vergleiche das Feld version mit version im Frontmatter der lokalen SKILL.md. '
        + 'Sind sie gleich und skill_md identisch mit der lokalen Datei, melde nur, dass der Skill aktuell ist, und ändere nichts. '
        + `Sonst schreibe skill_md nach ${dir}/SKILL.md und settings_json nach ${dir}/settings.json (UTF-8 ohne BOM, Inhalt unverändert); config.json bleibt. `
        + 'Melde alte und neue version. Den Token nie ausgeben.';
    return `claudetask:${encodeURIComponent(prompt)}`;
}

// Startknopf für ps-review: ↻ wenn seit dem letzten Review gepusht wurde, sonst ▶.
export function ReviewStartLink({ pr, strings }) {
    const stale = pr.review?.stale;
    return (
        <a
            href={reviewCommandHref(pr)}
            title={stale ? strings.rereview : strings.start_review}
            className={`inline-flex h-5 w-5 shrink-0 items-center justify-center rounded ${stale
                ? 'text-amber-600 hover:text-amber-700 dark:text-amber-400 dark:hover:text-amber-300'
                : 'text-gray-300 hover:text-indigo-600 dark:text-gray-600 dark:hover:text-indigo-400'}`}
        >
            {stale ? '↻' : (
                <svg viewBox="0 0 24 24" fill="currentColor" className="h-3 w-3" aria-hidden="true"><path d="M7 4.5v15a1 1 0 0 0 1.5.87l12-7.5a1 1 0 0 0 0-1.74l-12-7.5A1 1 0 0 0 7 4.5z" /></svg>
            )}
        </a>
    );
}

// Jira-Keys im Titel als Pill mit Link auf das Ticket, der Rest verlinkt wie
// gehabt (verschachtelte Links sind nicht erlaubt, daher je Textstück ein Link).
// Die Statusfarbe (data-jira-tone) setzt das Userscript planstack-jira-status.
export const JIRA_URL = 'https://clickbits.atlassian.net/browse/';
const JIRA_KEY = /\b((?:MN|AR|CON|EI)-\d+)\b/;

/** Jira-Keys eines PR: aus dem Titel und vom verknüpften Planstack-Task. */
export function jiraKeysOf(pr) {
    const keys = (pr.title ?? '').match(new RegExp(JIRA_KEY.source, 'g')) ?? [];
    if (pr.task?.jiraKey) keys.push(pr.task.jiraKey);
    return [...new Set(keys)];
}

// Map je Jira-Key aus dem Userscript planstack-jira-status; ohne Userscript leer.
function useJiraMap(eventName) {
    const [map, setMap] = useState({});
    const last = useRef('');
    useEffect(() => {
        const onData = (event) => {
            if (typeof event.detail !== 'string' || event.detail === last.current) return;
            try {
                setMap(JSON.parse(event.detail));
                last.current = event.detail;
            } catch {
                /* fremdes Event */
            }
        };
        document.addEventListener(eventName, onData);
        document.dispatchEvent(new CustomEvent('planstack:jira-epics-request'));
        return () => document.removeEventListener(eventName, onData);
    }, [eventName]);
    return map;
}

/** Epic je Jira-Key: {key, name} oder null. */
export const useJiraEpics = () => useJiraMap('planstack:jira-epics');

/** Ticket-Titel je Jira-Key. */
export const useJiraSummaries = () => useJiraMap('planstack:jira-summaries');

/** Name des Assignees je Jira-Key oder null. */
export const useJiraAssignees = () => useJiraMap('planstack:jira-assignees');

// Planstack-Task aus dem Titelanfang „<PROJEKT>-<TASK>: …“ (vom Server aufgelöst).
function TaskPill({ task }) {
    const hint = ['Planstack', task.status, task.summary].filter(Boolean).join(' — ');
    return (
        <>
            <img src="/images/planstack-logo.png" alt="" aria-hidden="true" className="mr-1 inline-block h-3.5 w-3.5 rounded-sm align-[-2px]" />
            <a
                href={task.url}
                title={hint}
                data-ps-tone={task.tone}
                className="ps-pill mr-0.5 inline-block rounded-full border px-1.5 align-[1px] font-mono text-[11px] font-semibold leading-4 hover:underline"
            >
                {task.key}
            </a>
        </>
    );
}

function JiraPill({ jiraKey }) {
    return (
        <a
            href={JIRA_URL + jiraKey}
            target="_blank"
            rel="noreferrer"
            title={`Jira: ${jiraKey}`}
            data-jira-key={jiraKey}
            className="jira-pill mr-0.5 inline-block rounded-full border px-1.5 align-[1px] font-mono text-[11px] font-semibold leading-4 hover:underline"
        >
            {jiraKey}
        </a>
    );
}

export function JiraTitle({ title, renderText, task }) {
    const text = title ?? '';
    const at = task ? text.indexOf(task.key) : -1;
    if (at !== -1 && !text.slice(0, at).trim()) {
        const rest = text.slice(at + task.key.length);
        // Jira-Ticket des Tasks direkt dahinter, außer der Titel nennt es selbst.
        const jira = task.jiraKey && !rest.includes(task.jiraKey) ? task.jiraKey : null;
        return (
            <>
                <TaskPill task={task} />
                {jira && <JiraPill jiraKey={jira} />}
                <JiraTitle title={rest} renderText={renderText} />
            </>
        );
    }
    return text.split(JIRA_KEY).map((part, i) => (
        i % 2
            ? (
                <JiraPill key={i} jiraKey={part} />
            )
            : part && <React.Fragment key={i}>{renderText ? renderText(part) : part}</React.Fragment>
    ));
}

export function PoBadge({ count, strings }) {
    if (!count) return null;
    return (
        <span
            title={strings.po_decisions.replace(':count', count)}
            className="inline-flex shrink-0 items-center rounded px-1.5 py-0.5 text-[11px] font-semibold bg-indigo-100 text-indigo-800 dark:bg-indigo-900/50 dark:text-indigo-300"
        >
            PO{count > 1 ? ` ${count}` : ''}
        </span>
    );
}

export function StateBadge({ state, strings }) {
    const tone = {
        OPEN: 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300',
        MERGED: 'bg-purple-100 text-purple-800 dark:bg-purple-900/40 dark:text-purple-300',
        CLOSED: 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300',
    }[state];
    return (
        <span className={`inline-flex items-center rounded px-1.5 py-0.5 text-[11px] font-medium ${tone}`}>
            {strings[`state_${state.toLowerCase()}`] ?? state}
        </span>
    );
}

export function RunningBadge({ running, strings }) {
    return (
        <span className="inline-flex items-center gap-1 rounded px-1.5 py-0.5 text-[11px] font-medium bg-sky-100 text-sky-800 dark:bg-sky-900/40 dark:text-sky-300">
            <span className="h-1.5 w-1.5 rounded-full bg-sky-500 animate-pulse" />
            {strings.review_running.replace(':time', formatDate(running.startedAt))}
            {running.reviewer ? ` · ${running.reviewer}` : ''}
        </span>
    );
}

// Kompakt für die Liste: nur der pulsierende Punkt, der Text im Tooltip.
export function RunningDot({ running, strings }) {
    const text = strings.review_running.replace(':time', formatDate(running.startedAt)) + (running.reviewer ? ` · ${running.reviewer}` : '');
    return (
        <span title={text} className="relative inline-flex h-2 w-2 shrink-0">
            <span className="absolute inline-flex h-full w-full rounded-full bg-sky-400 opacity-75 animate-ping" />
            <span className="relative inline-flex h-2 w-2 rounded-full bg-sky-500" />
        </span>
    );
}

export function FixingDot({ fixing, strings }) {
    const text = strings.fix_status_running.replace(':time', formatDate(fixing.startedAt)) + (fixing.requestedBy ? ` · ${fixing.requestedBy}` : '');
    return (
        <span title={text} className="relative inline-flex h-2 w-2 shrink-0">
            <span className="absolute inline-flex h-full w-full rounded-full bg-amber-400 opacity-75 animate-ping" />
            <span className="relative inline-flex h-2 w-2 rounded-full bg-amber-500" />
        </span>
    );
}

export function formatDuration(startIso, endIso) {
    if (!startIso || !endIso) return null;
    const minutes = Math.max(0, Math.round((new Date(endIso) - new Date(startIso)) / 60000));
    return minutes < 60 ? `${minutes} min` : `${Math.floor(minutes / 60)} h ${minutes % 60} min`;
}

const GROUP_SHORT = { Frontend: 'FE', Backend: 'BE' };

const okTone = 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300';
const openTone = 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300';

function reviewersTitle(approvals, strings) {
    const by = (state) => approvals.reviewers.filter((r) => r.state === state).map((r) => r.name);
    return [
        by('APPROVED').length ? `${strings.approved_by}: ${by('APPROVED').join(', ')}` : null,
        by('CHANGES_REQUESTED').length ? `${strings.changes_requested_by}: ${by('CHANGES_REQUESTED').join(', ')}` : null,
    ].filter(Boolean).join('\n') || strings.no_approvals;
}

const levelTone = 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-200';

// Stufe als Schild auf grauem Chip: trivial blass mit Haken, normal schlicht, high amber mit „!“, critical rot gefüllt.
const SHIELD = 'M12 3l8 3v6c0 5-3.5 8-8 9c-4.5-1-8-4-8-9V6z';
const LEVELS = {
    trivial: { color: 'text-gray-400 dark:text-gray-500', icon: <><path d={SHIELD} /><path d="M9 12l2 2l4-4" /></> },
    normal: { color: '', icon: <path d={SHIELD} /> },
    high: { color: 'text-amber-600 dark:text-amber-400', icon: <><path d={SHIELD} /><path d="M12 8v4M12 16h.01" /></> },
    critical: { color: 'text-red-600 dark:text-red-400', icon: <><path d={SHIELD} fill="currentColor" /><path d="M12 8v4M12 16h.01" stroke="white" /></> },
};

// Server = Backend, Monitor = Frontend; unbekannte Gruppen als Kürzel.
const GROUP_ICONS = {
    Backend: <><rect x="3" y="4" width="18" height="7" rx="1" /><rect x="3" y="13" width="18" height="7" rx="1" /><path d="M7 7.5h.01M7 16.5h.01" /></>,
    Frontend: <><rect x="3" y="4" width="18" height="12" rx="1" /><path d="M8 20h8M12 16v4" /></>,
};

function ChipIcon({ children, className = '' }) {
    return (
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" className={`h-3.5 w-3.5 ${className}`} aria-hidden="true">
            {children}
        </svg>
    );
}

function GroupIcon({ group }) {
    return GROUP_ICONS[group] ? <ChipIcon>{GROUP_ICONS[group]}</ChipIcon> : <span>{GROUP_SHORT[group] ?? group}</span>;
}

const requirementUnknown = (approvals) => approvals.level == null && approvals.groups === null;

// Kompakt für die Liste: „1/2“, Stufe als Schild mit Icons der Critical-Files-Gruppen,
// je Gruppe des früheren Checks Icon + „1/2“, offene Änderungswünsche „✗ 1“.
// Ungelöste Review-Threads verdrängen den Approve-Zähler: erst Kommentare klären.
export function ApprovalChips({ approvals, unresolvedThreads = 0, strings }) {
    const chip = 'rounded px-1.5 py-0.5 font-mono text-[11px]';
    const critical = approvals.criticalGroups ?? [];
    const level = LEVELS[approvals.level];
    return (
        <span className="inline-flex items-center gap-1 whitespace-nowrap" title={`${reviewersTitle(approvals, strings)}\n\n${strings.approvals_hint}`}>
            {unresolvedThreads > 0 ? <ThreadsBadge count={unresolvedThreads} strings={strings} /> : (
                <span className={`${chip} ${approvals.approved >= approvals.required ? okTone : openTone}`}>
                    {approvals.approved >= approvals.required ? '✓ ' : ''}{approvals.approved}/{approvals.required}
                </span>
            )}
            {approvals.level && unresolvedThreads === 0 && (
                <span className={`${chip} inline-flex items-center gap-0.5 ${levelTone}`} title={[`${strings.review_level}: ${approvals.level}`, critical.length ? `${strings.critical_files}: ${critical.join(', ')}` : null].filter(Boolean).join('\n')}>
                    {level ? <ChipIcon className={level.color}>{level.icon}</ChipIcon> : approvals.level}
                    {critical.map((g) => <GroupIcon key={g} group={g} />)}
                </span>
            )}
            {(approvals.groups ?? []).map((g) => (
                <span key={g.label} className={`${chip} inline-flex items-center gap-0.5 ${g.approved >= g.required ? okTone : openTone}`} title={g.label}>
                    <GroupIcon group={g.label} /> {g.approved}/{g.required}
                </span>
            ))}
            {requirementUnknown(approvals) && <span className={`${chip} text-gray-400`} title={strings.approvals_unknown}>?</span>}
            {approvals.changesRequested > 0 && (
                <span className={`${chip} bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300`}>✗ {approvals.changesRequested}</span>
            )}
        </span>
    );
}

function ThreadsBadge({ count, strings }) {
    return (
        <span className="inline-flex shrink-0 items-center gap-0.5 rounded-full bg-orange-100 px-1.5 py-0.5 text-[10px] font-semibold text-orange-700 dark:bg-orange-900/50 dark:text-orange-300" title={strings.unresolved_comments}>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" className="h-3 w-3" aria-hidden="true">
                <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" />
            </svg>
            {count}
        </span>
    );
}

export function ApprovalPanel({ approvals, strings }) {
    const row = (label, approved, required) => (
        <div className="flex items-center justify-between text-sm">
            <span className="text-gray-600 dark:text-gray-300">{label}</span>
            <span className={`rounded px-1.5 py-0.5 font-mono text-xs ${approved >= required ? okTone : openTone}`}>{approved} / {required}</span>
        </div>
    );
    return (
        <section className="bg-white dark:bg-gray-800 rounded-lg shadow p-5 space-y-3">
            <div className="flex items-center justify-between">
                <h3 className="font-semibold text-gray-900 dark:text-gray-100" title={strings.approvals_hint}>{strings.approvals}</h3>
                <span className={`rounded px-2 py-0.5 text-xs font-medium ${approvals.fulfilled ? okTone : openTone}`}>
                    {approvals.fulfilled ? strings.approvals_fulfilled : strings.approvals_missing}
                </span>
            </div>
            <div className="space-y-1.5">
                {row(strings.approvals_general, approvals.approved, approvals.required)}
                {(approvals.groups ?? []).map((g) => (
                    <React.Fragment key={g.label}>{row(`${g.label}${g.team ? ` (${g.team})` : ''}`, g.approved, g.required)}</React.Fragment>
                ))}
                {approvals.level && (
                    <p className="text-xs text-gray-500 dark:text-gray-400">
                        {strings.review_level}: <span className="font-mono">{approvals.level}</span>
                        {' · '}
                        {approvals.criticalGroups?.length ? `${strings.critical_files}: ${(approvals.criticalGroups ?? []).join(', ')}` : strings.no_critical_files}
                    </p>
                )}
                {requirementUnknown(approvals) && <p className="text-xs text-gray-400">{strings.approvals_unknown}</p>}
                {!approvals.level && approvals.groups?.length === 0 && <p className="text-xs text-gray-400">{strings.no_critical_files}</p>}
            </div>
            {approvals.reviewers.length === 0 ? (
                <p className="text-sm text-gray-500 dark:text-gray-400">{strings.no_approvals}</p>
            ) : (
                <ul className="space-y-1 border-t border-gray-100 dark:border-gray-700 pt-3">
                    {approvals.reviewers.map((r) => (
                        <li key={r.name} className="flex items-center justify-between gap-2 text-sm">
                            <span className="flex items-center gap-1.5 text-gray-900 dark:text-gray-100">
                                <span className={r.state === 'APPROVED' ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}>
                                    {r.state === 'APPROVED' ? '✓' : '✗'}
                                </span>
                                {r.name}
                            </span>
                            <span className="text-xs text-gray-500 dark:text-gray-400">
                                {r.outdated ? `${strings.approval_outdated} · ` : ''}{formatDate(r.submittedAt)}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

export const LEVEL_TONE = {
    CRITICAL: 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-300',
    IMPORTANT: 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300',
    HINT: 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300',
};

export function FindingCounts({ review }) {
    return (
        <span className="inline-flex gap-1 font-mono text-xs">
            <span className={`rounded px-1.5 py-0.5 ${review.critical ? LEVEL_TONE.CRITICAL : 'text-gray-400'}`}>{review.critical}</span>
            <span className={`rounded px-1.5 py-0.5 ${review.important ? LEVEL_TONE.IMPORTANT : 'text-gray-400'}`}>{review.important}</span>
            <span className={`rounded px-1.5 py-0.5 ${review.hint ? LEVEL_TONE.HINT : 'text-gray-400'}`}>{review.hint}</span>
        </span>
    );
}

// risk: hoch = schlecht (rot), ai: niedrig = schlecht (rot).
export function ScoreBar({ value, title, tone }) {
    // Ältere Reviews haben keine PO-Bewertung.
    if (value === null || value === undefined) {
        return <span className="font-mono text-xs text-gray-400 dark:text-gray-500">–</span>;
    }
    const bad = tone === 'risk' ? value : 100 - value;
    // PO-Sichtung ist kein Gut/Schlecht, nur Aufmerksamkeit.
    const color = tone === 'po'
        ? (value >= 67 ? 'bg-indigo-600' : value >= 34 ? 'bg-indigo-400' : 'bg-indigo-200')
        : bad >= 67 ? 'bg-red-500' : bad >= 34 ? 'bg-amber-500' : 'bg-green-500';
    return (
        <div className="flex items-center gap-2" title={title ?? undefined}>
            <div className="h-1.5 w-12 rounded bg-gray-200 dark:bg-gray-700 overflow-hidden">
                <div className={`h-full ${color}`} style={{ width: `${value}%` }} />
            </div>
            <span className="font-mono text-xs text-gray-700 dark:text-gray-300">{value}</span>
        </div>
    );
}

export function Markdown({ html }) {
    if (!html) return null;
    return <div className="md-content" dangerouslySetInnerHTML={{ __html: html }} />;
}
