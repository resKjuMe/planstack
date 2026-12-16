// ==UserScript==
// @name         Planstack-Jira-Status
// @namespace    https://planstack.eskju.net/
// @version      2026-12-16.3
// @description  Färbt die Jira-Pills in Planstack-PR-Titeln nach dem Ticket-Status (grau To Do, blau in Arbeit, violett In Review und approved, indigo Product-Review, grün erledigt) und liefert Titel, Epic und Assignee je Ticket für Jira-Titel und Filter der PR-Liste. Abruf über die eingeloggte Jira-Session, kein Token nötig.
// @author       Christian Mietze <christian.mietze@clockodo.com>
// @match        https://planstack.eskju.net/*
// @icon         https://planstack.eskju.net/favicon.svg
// @grant        GM_xmlhttpRequest
// @connect      clickbits.atlassian.net
// @updateURL    https://planstack.eskju.net/userscripts/planstack-jira-status.user.js
// @downloadURL  https://planstack.eskju.net/userscripts/planstack-jira-status.user.js
// @run-at       document-idle
// ==/UserScript==

(function () {
    'use strict';

    // Planstack rendert die Pills (a.jira-pill[data-jira-key]), die Farbe je
    // data-jira-tone steht in dessen app.css.
    const PILL = 'a.jira-pill[data-jira-key]';
    const JIRA = 'https://clickbits.atlassian.net';
    const CACHE_MS = 5 * 60 * 1000;
    const BATCH = 50;

    // Erst der Statusname, sonst die Jira-Statuskategorie.
    const NAME_TONES = { 'product-review': 'po', 'in review': 'review', approved: 'review' };
    const CATEGORY_TONES = { new: 'new', indeterminate: 'progress', done: 'done' };

    // Epics, Titel und Assignees für die PR-Liste: Antwort als JSON-String, damit das
    // Event die Sandbox des Userscripts verlassen kann.
    const EPICS_EVENT = 'planstack:jira-epics';
    const SUMMARIES_EVENT = 'planstack:jira-summaries';
    const ASSIGNEES_EVENT = 'planstack:jira-assignees';
    const EPICS_REQUEST = 'planstack:jira-epics-request';

    const cache = new Map(); // 'MN-1234' -> { tone, name, summary, assignee, epic: {key, name}|null|undefined, ts }
    const inFlight = new Set();
    let timer = null;

    function paint(el) {
        const entry = cache.get(el.dataset.jiraKey);
        if (!entry) return;
        if (el.dataset.jiraTone !== entry.tone) el.dataset.jiraTone = entry.tone;
        const tip = 'Jira: ' + el.dataset.jiraKey + ' · ' + entry.name;
        if (el.title !== tip) el.title = tip;
    }

    const level = (fields) => (fields && fields.issuetype && fields.issuetype.hierarchyLevel);
    const asEpic = (issue) => ({ key: issue.key, name: (issue.fields && issue.fields.summary) || issue.key });

    // Epic = das Ticket selbst, sein Parent oder (bei Unteraufgaben) der Parent
    // des Parents; den liefert erst ein zweiter Abruf (undefined = offen).
    function epicOf(issue) {
        const fields = issue.fields || {};
        const parent = fields.parent;
        if (level(fields) >= 1) return asEpic(issue);
        if (!parent) return null;
        if (level(parent.fields) === 1) return asEpic(parent);
        return fields.issuetype && fields.issuetype.subtask ? undefined : null;
    }

    function store(issue) {
        const fields = issue.fields || {};
        const st = fields.status || {};
        const name = st.name || '';
        cache.set(issue.key, {
            tone: NAME_TONES[name.trim().toLowerCase()] || CATEGORY_TONES[st.statusCategory && st.statusCategory.key] || 'new',
            name: name || 'Status unbekannt',
            summary: fields.summary || '',
            assignee: (fields.assignee && fields.assignee.displayName) || null,
            epic: epicOf(issue),
            ts: Date.now(),
        });
    }

    function search(keys, fields, onIssues, onEnd) {
        const url = JIRA + '/rest/api/3/search/jql?jql=' + encodeURIComponent('key in (' + keys.join(',') + ')') +
            '&fields=' + fields + '&maxResults=' + keys.length;
        GM_xmlhttpRequest({
            method: 'GET',
            url: url,
            headers: { Accept: 'application/json' },
            timeout: 12000,
            onload: function (res) {
                if (res.status >= 200 && res.status < 300) {
                    try {
                        onIssues(JSON.parse(res.responseText).issues || []);
                    } catch (e) {
                        console.debug('[PlanstackJiraStatus] Antwort kein JSON');
                    }
                } else {
                    console.debug('[PlanstackJiraStatus] Jira HTTP ' + res.status + ' (eingeloggt?)');
                }
                onEnd();
            },
            onerror: onEnd,
            ontimeout: onEnd,
        });
    }

    function fetchBatch(keys) {
        keys.forEach(function (k) { inFlight.add(k); });
        const stories = new Map(); // Story-Key -> Unteraufgaben
        search(keys, 'status,summary,assignee,issuetype,parent', function (issues) {
            issues.forEach(function (issue) {
                store(issue);
                const parent = issue.fields && issue.fields.parent;
                if (cache.get(issue.key).epic === undefined && parent) {
                    stories.set(parent.key, (stories.get(parent.key) || []).concat(issue.key));
                }
            });
        }, function () {
            if (stories.size === 0) return done(keys);
            search(Array.from(stories.keys()), 'issuetype,parent', function (issues) {
                issues.forEach(function (story) {
                    const parent = story.fields && story.fields.parent;
                    const epic = parent && level(parent.fields) === 1 ? asEpic(parent) : null;
                    (stories.get(story.key) || []).forEach(function (k) { cache.get(k).epic = epic; });
                });
            }, function () { done(keys); });
        });
    }

    function done(keys) {
        keys.forEach(function (k) {
            inFlight.delete(k);
            const entry = cache.get(k);
            if (entry && entry.epic === undefined) entry.epic = null;
        });
        document.querySelectorAll(PILL).forEach(paint);
        emitEpics();
    }

    function emitEpics() {
        const epics = {};
        const summaries = {};
        const assignees = {};
        cache.forEach(function (entry, key) {
            epics[key] = entry.epic;
            summaries[key] = entry.summary;
            assignees[key] = entry.assignee;
        });
        document.dispatchEvent(new CustomEvent(EPICS_EVENT, { detail: JSON.stringify(epics) }));
        document.dispatchEvent(new CustomEvent(SUMMARIES_EVENT, { detail: JSON.stringify(summaries) }));
        document.dispatchEvent(new CustomEvent(ASSIGNEES_EVENT, { detail: JSON.stringify(assignees) }));
    }

    function scan() {
        timer = null;
        const now = Date.now();
        const missing = new Set();
        document.querySelectorAll(PILL).forEach(function (el) {
            const key = el.dataset.jiraKey;
            const entry = cache.get(key);
            if (entry) paint(el);
            if ((!entry || now - entry.ts > CACHE_MS) && !inFlight.has(key)) missing.add(key);
        });
        const keys = Array.from(missing);
        for (let i = 0; i < keys.length; i += BATCH) fetchBatch(keys.slice(i, i + BATCH));
    }

    function schedule() {
        if (!timer) timer = setTimeout(scan, 150);
    }

    // Inertia tauscht Seiten und Zeilen ohne Reload aus.
    new MutationObserver(schedule).observe(document.body, { childList: true, subtree: true });
    document.addEventListener(EPICS_REQUEST, emitEpics);
    setInterval(schedule, CACHE_MS);
    schedule();
})();
