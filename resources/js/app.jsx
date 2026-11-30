import React from 'react';
import { createRoot } from 'react-dom/client';
import { createInertiaApp, router } from '@inertiajs/react';
import BladePage from './shell/pages/BladePage.jsx';
import Dashboard from './shell/pages/Dashboard.jsx';
import Daily from './shell/pages/Daily.jsx';
import Retro from './shell/pages/Retro.jsx';
import ProjectWorkspace from './shell/pages/ProjectWorkspace.jsx';
import ProjectsIndex from './shell/pages/ProjectsIndex.jsx';
import PullRequestsIndex from './shell/pages/PullRequestsIndex.jsx';
import PullRequestShow from './shell/pages/PullRequestShow.jsx';
import PullRequestInsights from './shell/pages/PullRequestInsights.jsx';
import ProjectCreate from './shell/pages/ProjectCreate.jsx';
import ProjectEdit from './shell/pages/ProjectEdit.jsx';
import ProjectAccess from './shell/pages/ProjectAccess.jsx';
import ProjectPhases from './shell/pages/ProjectPhases.jsx';
import ProjectClaude from './shell/pages/ProjectClaude.jsx';
import TaskCreate from './shell/pages/TaskCreate.jsx';
import TaskEdit from './shell/pages/TaskEdit.jsx';
import TaskShow from './shell/pages/TaskShow.jsx';
import ConcernEdit from './shell/pages/ConcernEdit.jsx';
import TeamsIndex from './shell/pages/TeamsIndex.jsx';
import TeamCreate from './shell/pages/TeamCreate.jsx';
import TeamShow from './shell/pages/TeamShow.jsx';
import Profile from './shell/pages/Profile.jsx';
import Statistics from './shell/pages/Statistics.jsx';
import FaqIndex from './shell/pages/FaqIndex.jsx';
import FaqStatusLogic from './shell/pages/FaqStatusLogic.jsx';
import FaqCommands from './shell/pages/FaqCommands.jsx';
import Changelog from './shell/pages/Changelog.jsx';
import SkillSetup from './shell/pages/SkillSetup.jsx';
import PlanstackCiSetup from './shell/pages/PlanstackCiSetup.jsx';
import ClaudetaskSetup from './shell/pages/ClaudetaskSetup.jsx';
import Organization from './shell/pages/Organization.jsx';
import OrganizationActivity from './shell/pages/OrganizationActivity.jsx';
import OrganizationCustomFields from './shell/pages/OrganizationCustomFields.jsx';
import OrganizationStatuses from './shell/pages/OrganizationStatuses.jsx';
import OrganizationStatusEffects from './shell/pages/OrganizationStatusEffects.jsx';
import OrganizationEvents from './shell/pages/OrganizationEvents.jsx';
import OrganizationEventsEffects from './shell/pages/OrganizationEventsEffects.jsx';

// Seiten-Registry: „BladePage" bettet noch nicht migrierte Blade-Seiten ein,
// echte React-Seiten werden namentlich aufgelöst. Unbekannte Namen fallen auf
// BladePage zurück. Dashboard ist die Startseite (Ziel des Logos);
// ProjectWorkspace hostet die Projekt-Unterseiten (clientseitig umgeschaltet,
// 0 Server-Calls beim Tab-Wechsel); ProjectsIndex ist die Liste.
const pages = {
    BladePage,
    Dashboard,
    Daily,
    Retro,
    ProjectWorkspace,
    ProjectsIndex,
    PullRequestsIndex,
    PullRequestShow,
    PullRequestInsights,
    ProjectCreate,
    ProjectEdit,
    ProjectAccess,
    ProjectPhases,
    ProjectClaude,
    TaskCreate,
    TaskEdit,
    TaskShow,
    ConcernEdit,
    TeamsIndex,
    TeamCreate,
    TeamShow,
    Profile,
    Statistics,
    FaqIndex,
    FaqStatusLogic,
    FaqCommands,
    Changelog,
    SkillSetup,
    PlanstackCiSetup,
    ClaudetaskSetup,
    Organization,
    OrganizationActivity,
    OrganizationCustomFields,
    OrganizationStatuses,
    OrganizationStatusEffects,
    OrganizationEvents,
    OrganizationEventsEffects,
};

createInertiaApp({
    resolve: (name) => pages[name] ?? BladePage,
    setup({ el, App, props }) {
        createRoot(el).render(<App {...props} />);
    },
    progress: { color: '#FF4B3E' },
});

// Server-gerenderte <a>-Links (in den eingebetteten Blade-Inhalten) sind keine
// Inertia-Links. Dieser delegierte Handler fängt gleiche-Ursprung-Klicks ab und
// leitet sie über den Inertia-Router — so navigiert die ganze App ohne Reload.
// Ausgenommen: neue-Tab/Modifier-Klicks, target, download, data-native,
// Anker/mailto/tel und fremde Origins.
document.addEventListener('click', (e) => {
    if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) {
        return;
    }
    const a = e.target.closest('a[href]');
    if (!a) return;
    if (a.hasAttribute('data-native') || a.hasAttribute('download') || (a.target && a.target !== '_self')) {
        return;
    }
    const href = a.getAttribute('href');
    if (!href || href.startsWith('#') || href.startsWith('mailto:') || href.startsWith('tel:')) {
        return;
    }
    const url = new URL(a.href, window.location.origin);
    if (url.origin !== window.location.origin) return;

    e.preventDefault();
    router.visit(url.href);
});

// Sicherheitsnetz: Antwortet ein angesteuerter Endpunkt nicht mit einer gültigen
// Inertia-Antwort (z. B. ein Download oder eine noch nicht umgestellte Route),
// weicht Inertia auf einen echten Full-Load aus, statt einen Fehler zu zeigen.
router.on('invalid', (event) => {
    const responseUrl = event.detail?.response?.request?.responseURL;
    if (responseUrl) {
        event.preventDefault();
        window.location.href = responseUrl;
    }
});
