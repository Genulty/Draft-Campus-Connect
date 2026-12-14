// Page logic: welcome page, sign in / password reset, and the dashboard.
const welcomePage = document.getElementById('welcome-page');
const loginPage = document.getElementById('login-page');
const dashboardPage = document.getElementById('dashboard-page');
const form = document.getElementById('login-form');
const message = document.getElementById('message');

let portalEnvironmentState = {demo:false};
function updateEnvironmentPresentation(environment) {
  portalEnvironmentState = environment || {demo:false};
  // Environment details remain available to the centralized reporting reference.
}

function clearStatReference() {
  const reference = document.getElementById('ir-reporting-definitions');
  reference?.close(); reference?.remove();
}

async function showDashboard(user) {
  clearStatReference();
  dashboardPage.dataset.role = user.role;
  document.getElementById('me-name').textContent = user.name;
  document.getElementById('me-email').textContent = user.email;
  document.getElementById('me-role').textContent = user.role === 'StatDept' ? 'Stat Department' : user.role;
  document.getElementById('me-id').textContent = `ID ${user.id}`;
  document.getElementById('portal-name').textContent = user.role === 'StatDept' ? 'Institutional Research & Analytics' : `${user.role} portal`;
  welcomePage.hidden = true;
  loginPage.hidden = true;
  dashboardPage.hidden = false;
  const { views, environment } = await (await fetch('/api/views')).json();
  updateEnvironmentPresentation(environment);
  const nav = document.getElementById('nav');
  const links = views.map((v) => {
    const a = document.createElement('a');
    a.href = `#${v.id}`;
    a.textContent = user.role === 'StatDept' && v.id === 'ir-reports' ? 'Institutional Reports' : v.label;
    a.dataset.view = v.id;
    return a;
  });
  nav.replaceChildren(...(user.role === 'StatDept' ? irSidebarGroups(links) : user.role === 'Admin' ? adminSidebarGroups(links) : links));
  return openDashboardLocation();
}

// ---------- Admin sidebar: the same links, routes and handlers, grouped into collapsible categories ----------
const ADMIN_NAV_LABELS = {
  'admin-overview': 'Overview', 'create-user': 'Create User', 'reset-password': 'Reset a Password', 'update-user-info': 'Update User Info',
  'recovery-emails': 'Recovery Email Requests', 'student-records': 'Student Records', 'admin-register': 'Register a Student',
  holds: 'Student Holds', 'program-requests': 'Major & Minor Requests', 'create-course': 'Create Course', 'edit-course': 'Edit a Course',
  catalog: 'Course Catalog', 'prereq-search': 'Prerequisite Search', 'create-section': 'Create Section', 'edit-section': 'Edit a Section',
  'cancel-sections': 'Cancel a Section', 'master-schedule': 'Master Schedule', 'manage-departments': 'Manage Departments',
  'manage-programs': 'Edit Majors & Minors', programs: 'Majors & Minors', 'faculty-departments': 'Faculty Departments',
  'faculty-roster': 'Faculty Workload', 'buildings-rooms': 'Buildings & Rooms', 'room-availability': 'Room Availability',
  audit: 'Audit Log', inbox: 'Inbox', account: 'My Account',
};
const ADMIN_NAV_GROUPS = [
  ['User Management', 'users', ['create-user', 'reset-password', 'update-user-info', 'recovery-emails']],
  ['Student Management', 'student', ['student-records', 'admin-register', 'holds', 'program-requests']],
  ['Course Management', 'course', ['create-course', 'edit-course', 'catalog', 'prereq-search']],
  ['Section Management', 'section', ['create-section', 'edit-section', 'cancel-sections', 'master-schedule']],
  ['Departments & Programs', 'departments', ['manage-departments', 'manage-programs', 'programs', 'faculty-departments']],
  ['Faculty Management', 'faculty', ['faculty-roster']],
  ['Facilities', 'facilities', ['buildings-rooms', 'room-availability']],
  ['System Administration', 'system', ['audit']],
];
// Minimal 24px outline icons drawn with the text colour (no icon library).
const ADMIN_NAV_ICONS = {
  overview: '<path d="M3 11l9-7 9 7v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/>',
  users: '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.6-3.6 3.3-5.5 6.5-5.5s5.9 1.9 6.5 5.5M16 4.5a3.5 3.5 0 0 1 0 7M18.5 14.8c1.7.8 2.8 2.6 3 5.2"/>',
  student: '<path d="M2 9l10-5 10 5-10 5z"/><path d="M6 11v5c0 1.7 2.7 3 6 3s6-1.3 6-3v-5M22 9v6"/>',
  course: '<path d="M5 3h12a2 2 0 0 1 2 2v16H7a2 2 0 0 1-2-2z"/><path d="M5 17a2 2 0 0 1 2-2h12"/>',
  section: '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
  departments: '<path d="M4 21V8l8-5 8 5v13M9 21v-6h6v6M3 21h18"/>',
  faculty: '<rect x="3" y="7" width="18" height="13" rx="2"/><path d="M9 7V5a2 2 0 0 1 2-2h2a2 2 0 0 1 2 2v2M3 13h18"/>',
  facilities: '<rect x="5" y="3" width="14" height="18" rx="1"/><path d="M9 7h2M13 7h2M9 11h2M13 11h2M10 21v-4h4v4"/>',
  system: '<path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6z"/><path d="M9 12l2 2 4-4"/>',
  inbox: '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
  account: '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="10" r="3"/><path d="M6.5 18.2c1.3-2 3.2-3 5.5-3s4.2 1 5.5 3"/>',
  chevron: '<path d="M9 6l6 6-6 6"/>',
};
function adminNavIcon(name, className = 'admin-nav-icon') {
  const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
  svg.setAttribute('viewBox', '0 0 24 24');
  svg.setAttribute('class', className);
  svg.setAttribute('aria-hidden', 'true');
  svg.setAttribute('focusable', 'false');
  svg.innerHTML = ADMIN_NAV_ICONS[name];
  return svg;
}
function adminNavLink(link, icon) {
  const label = el('span', 'admin-nav-text', ADMIN_NAV_LABELS[link.dataset.view] || link.textContent);
  link.replaceChildren(...(icon ? [adminNavIcon(icon)] : []), label);
  return link;
}
function setAdminNavGroup(group, open) {
  group.querySelector('.admin-nav-toggle').setAttribute('aria-expanded', String(open));
  group.querySelector('.admin-nav-items').hidden = !open;
}
function adminSidebarGroups(links) {
  const byId = new Map(links.map(link => [link.dataset.view, link]));
  const take = id => { const link = byId.get(id); byId.delete(id); return link; };
  const items = [];
  const overview = take('admin-overview');
  if (overview) items.push(adminNavLink(overview, 'overview'));
  ADMIN_NAV_GROUPS.forEach(([label, icon, ids], index) => {
    const members = ids.map(take).filter(Boolean);
    if (!members.length) return;
    const group = el('div', 'admin-nav-group');
    const toggle = el('button', 'admin-nav-toggle');
    toggle.type = 'button';
    toggle.setAttribute('aria-controls', `admin-nav-items-${index}`);
    toggle.append(adminNavIcon(icon), el('span', 'admin-nav-text', label), adminNavIcon('chevron', 'admin-nav-chevron'));
    const list = el('div', 'admin-nav-items');
    list.id = `admin-nav-items-${index}`;
    list.setAttribute('role', 'group');
    list.setAttribute('aria-label', label);
    list.append(...members.map(link => adminNavLink(link)));
    toggle.addEventListener('click', () => setAdminNavGroup(group, toggle.getAttribute('aria-expanded') !== 'true'));
    group.append(toggle, list);
    setAdminNavGroup(group, false);
    items.push(group);
  });
  // Pages not in a category (none today) stay reachable as standalone links; Inbox and My Account close the list.
  const inbox = take('inbox'), account = take('account');
  for (const link of byId.values()) items.push(adminNavLink(link));
  const bottom = el('div', 'admin-nav-bottom');
  bottom.append(...[inbox && adminNavLink(inbox, 'inbox'), account && adminNavLink(account, 'account')].filter(Boolean));
  if (bottom.childElementCount) items.push(bottom);
  return items;
}
// Open the category that holds the current page (direct links, Back/Forward and in-page links included).
function syncAdminNavigation(id) {
  const link = document.querySelector(`#nav a[data-view="${CSS.escape(id)}"]`);
  const group = link?.closest('.admin-nav-group');
  if (group) setAdminNavGroup(group, true);
}

// Retain direct links to the original counts report and reference landing page.
const statAnalyticsViews = ['stats', 'student-enrollment', 'course-analytics', 'enrollment-counts', 'academic-outcomes', 'ir-progression', 'ir-faculty', 'ir-reports'];
const statLegacyNavigation = { 'enrollment-counts': 'student-enrollment', 'academic-reference': 'catalog', 'ir-progression': 'student-enrollment', 'prereq-search': 'catalog' };
let currentView = null;
let currentParams = {};
let viewRequestId = 0;
// Hash parameters are data for the view; the role-specific navigation decides which view may open.
function openDashboardLocation() {
  const hash = location.hash.slice(1);
  const separator = hash.indexOf('?');
  const id = separator < 0 ? hash : hash.slice(0, separator);
  const params = Object.fromEntries(new URLSearchParams(separator < 0 ? '' : hash.slice(separator + 1)));
  const links = [...document.querySelectorAll('#nav a[data-view]')];
  if (dashboardPage.dataset.role === 'StatDept' && Object.hasOwn(statLegacyNavigation, id)) {
    return openView(id, params, null, 'replace');
  }
  const wanted = links.find((a) => a.dataset.view === id);
  const target = wanted || links[0];
  if (target) return openView(target.dataset.view, wanted ? params : {}, null, 'replace');
}

async function openView(id, params = {}, flash = null, historyMode = 'push') {
  if (dashboardPage.dataset.role === 'StatDept' && id === 'ir-reports' && params.report === 'progression') {
    params = {...params, report:'enrollment', dept:'', course:''};
    historyMode = 'replace';
  }
  document.getElementById('ir-reporting-definitions')?.close();
  const requestId = ++viewRequestId;
  const previousView = currentView;
  currentView = id;
  currentParams = params;
  const navigationId = dashboardPage.dataset.role === 'StatDept' ? (statLegacyNavigation[id] ?? id) : id;
  document.querySelectorAll('#nav a').forEach((a) => {
    const active = a.dataset.view === navigationId;
    a.classList.toggle('active', active);
    if (dashboardPage.dataset.role === 'StatDept' || dashboardPage.dataset.role === 'Admin') {
      if (active) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current');
    }
  });
  if (dashboardPage.dataset.role === 'Admin') syncAdminNavigation(navigationId);
  const qs = new URLSearchParams(params).toString();
  const hash = `#${id}${qs ? `?${qs}` : ''}`;
  if (location.hash !== hash) {
    history[historyMode === 'replace' ? 'replaceState' : 'pushState'](null, '', hash);
  }
  const blocks = document.getElementById('page-blocks');
  const title = document.getElementById('page-title');
  const subtitle = document.getElementById('page-subtitle');
  title.parentElement.dataset.view = id;
  if (id === 'overview') {
    title.textContent = 'Loading your dashboard…';
    subtitle.textContent = '';
  }
  const loading = el('p', 'view-loading', 'Loading…');
  loading.setAttribute('role', 'status');
  blocks.replaceChildren(loading);
  const isCurrent = () => requestId === viewRequestId && !blocks.closest('[hidden]');
  let res, page;
  try {
    res = await fetch(`/api/views/${id}${qs ? `?${qs}` : ''}`);
    if (!isCurrent()) return;
    if (res.status === 401) return showLogin();
    page = await res.json();
  } catch {
    if (!isCurrent()) return;
    page = { error: 'The page could not load. Try again.' };
  }
  // Ignore older responses when another lookup or filter request has started.
  if (!isCurrent()) return;
  if (!res || res.status >= 400 || !page || page.error) {
    title.textContent = 'Page unavailable';
    subtitle.textContent = '';
    const error = renderFlash({ ok: false, heading: 'Page unavailable', message: page?.error || 'Try again.' });
    error.setAttribute('role', 'alert');
    const retry = el('button', 'view-retry', 'Retry');
    retry.type = 'button';
    retry.addEventListener('click', () => openView(id, params, flash, 'replace'));
    blocks.replaceChildren(error, retry);
    return;
  }
  // Use the server-validated Master Schedule choices for refreshes and future filter changes.
  if (id === 'master-schedule' && res.ok) {
    const filters = (page.blocks || []).find((b) => b.type === 'filters')?.filters || [];
    const choices = filters.filter((f) => f.name === 'semester' || f.name === 'dept' || f.value !== '');
    if (choices.length >= 2) {
      currentParams = Object.fromEntries(choices.map((f) => [f.name, f.value]));
      history.replaceState(null, '', `#${id}?${new URLSearchParams(currentParams)}`);
    }
  }
  // Carry only the server-validated semester across Stat analytics navigation.
  // Department/course filters belong to each report; other roles retain their own navigation.
  if (dashboardPage.dataset.role === 'StatDept' && statAnalyticsViews.includes(id) && res.ok) {
    const selected = (page.blocks || []).find(b => b.type === 'filters')?.filters.find(f => f.name === 'semester')?.value;
    if (selected) {
      currentParams = { ...params, semester: selected };
      history.replaceState(null, '', `#${id}?${new URLSearchParams(currentParams)}`);
      for (const link of document.querySelectorAll('#nav a[data-view]')) {
        if (statAnalyticsViews.includes(link.dataset.view)) link.href = `#${link.dataset.view}?${new URLSearchParams({semester: selected})}`;
      }
    }
  }
  title.textContent = dashboardPage.dataset.role === 'StatDept' ? irPageTitle(id, page.title) : page.title;
  subtitle.textContent = dashboardPage.dataset.role === 'StatDept' ? irPageSubtitle(page, id) : (page.subtitle || '');
  const content = dashboardPage.dataset.role === 'StatDept' ? renderStatPage(page, id) : (page.blocks || []).map((b) => renderBlock(b, id));
  blocks.replaceChildren(...(flash ? [renderFlash(flash)] : []), ...content);
  if (dashboardPage.dataset.role === 'StatDept' && previousView !== id) { document.querySelector('.content').scrollTop = 0; window.scrollTo({ top: 0, left: 0 }); }
}

function renderStudentOverview(overview, viewId) {
  const root = el('div', 'student-overview');
  const section = (id, title, note) => {
    const panel = el('section', 'overview-panel');
    const heading = el('h3', null, title);
    heading.id = id;
    panel.setAttribute('aria-labelledby', id);
    panel.append(heading);
    if (note) panel.append(el('p', 'overview-note', note));
    return panel;
  };

  const summary = section('overview-summary', 'Academic summary');
  const summaryHead = el('div', 'overview-summary-head');
  summaryHead.append(summary.firstChild);
  if (overview.filter) {
    const filter = renderBlock(overview.filter, viewId, async (params) => {
      const request = openView(viewId, params);
      const requestId = viewRequestId;
      await request;
      if (requestId === viewRequestId && document.activeElement === document.body) {
        document.querySelector('.overview-summary-head select')?.focus();
      }
    });
    summaryHead.append(filter);
  }
  summary.append(summaryHead);

  const metrics = el('dl', 'overview-metrics');
  const metric = (label, value, note, details) => {
    const card = el('div', 'overview-metric');
    const body = el('dd');
    body.append(el('div', 'overview-value', value));
    if (note) body.append(el('p', 'overview-note', note));
    if (details?.length) {
      const list = el('ul', 'overview-details');
      for (const detail of details) list.append(el('li', null, detail));
      body.append(list);
    }
    card.append(el('dt', null, label), body);
    metrics.append(card);
  };

  for (const [kind, empty] of [['Major', 'Not on file'], ['Minor', 'None declared']]) {
    const programs = overview.programs.filter(p => p.kind === kind);
    const names = programs.map(p => p.name + (p.is_primary && programs.length > 1 ? ' (primary)' : ''));
    const missingDeclaration = programs.some(p => !p.declared);
    metric(kind, names.length > 1 ? `${names.length} on file` : names[0] || empty,
      missingDeclaration ? 'The primary major is on file without a declaration link.' : null,
      names.length > 1 ? names : null);
  }

  const count = overview.sections.length;
  metric('Cumulative GPA', overview.gpa ?? 'Unavailable', overview.gpa === null ? 'No GPA is available from course history.' : 'Based on course history.');
  metric('Credits earned', overview.provisional_credits, 'Provisional passing-course credits from Degree Audit.',
    overview.stored_credits === null ? null : [`Student record total: ${overview.stored_credits}`]);
  metric(overview.semester ? `${overview.semester} classes` : 'Semester classes',
    overview.semester ? `${count} registered ${count === 1 ? 'section' : 'sections'}` : 'Unavailable',
    overview.semester ? `${overview.enrolled_credits} enrolled credits` : 'No semesters are on file.');
  metric('Hold records on file', overview.hold_count, 'Current status is unavailable.',
    overview.holds.map(hold => `${hold.type}: ${hold.status}`));
  summary.append(metrics);
  root.append(summary);

  const shortcuts = el('nav', 'overview-panel overview-shortcuts');
  shortcuts.setAttribute('aria-labelledby', 'overview-actions');
  const shortcutHeading = el('h3', null, 'Quick actions');
  shortcutHeading.id = 'overview-actions';
  const links = el('div', 'overview-links');
  for (const id of ['schedule', 'register', 'degree-audit', 'grades', 'transcript']) {
    const navLink = document.querySelector(`#nav [data-view="${id}"]`);
    if (!navLink) continue;
    const link = el('a', null, navLink.textContent);
    link.href = navLink.getAttribute('href');
    link.addEventListener('click', async event => {
      if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
      event.preventDefault();
      const request = openView(id);
      const requestId = viewRequestId;
      await request;
      if (requestId === viewRequestId && !dashboardPage.hidden && document.activeElement === document.body) {
        document.getElementById('page-title').focus();
      }
    });
    links.append(link);
  }
  shortcuts.append(shortcutHeading, links);
  root.append(shortcuts);

  const weekly = section('overview-weekly', 'Weekly timetable', overview.semester);
  weekly.classList.add('overview-timetable');
  const weekdays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];
  const byDay = new Map(weekdays.map(day => [day, []]));
  let meetingCount = 0;
  for (const course of overview.sections) {
    for (const meeting of course.meetings) {
      if (!meeting.day || !meeting.time) continue;
      if (!byDay.has(meeting.day)) byDay.set(meeting.day, []);
      byDay.get(meeting.day).push({ ...meeting, course });
      meetingCount++;
    }
  }

  if (meetingCount) {
    const week = el('div', 'overview-week');
    for (const day of [...weekdays, 'Saturday', 'Sunday']) {
      const meetings = byDay.get(day);
      if (!meetings) continue;
      const column = el('div', 'overview-day');
      column.append(el('h4', null, day));
      if (!meetings.length) column.append(el('p', 'overview-note overview-no-meetings', 'No classes'));
      else {
        const list = el('ul', 'overview-meetings');
        meetings.sort((a, b) => a.starts_at.localeCompare(b.starts_at));
        for (const meeting of meetings) {
          const item = el('li', 'overview-meeting');
          item.append(el('span', 'overview-meeting-time', meeting.time),
            el('strong', null, meeting.course.title),
            el('span', 'overview-note', meeting.room ?? 'Room unavailable'),
            el('span', 'overview-meeting-kind', `${meeting.kind} · CRN ${meeting.course.crn}`));
          list.append(item);
        }
        column.append(list);
      }
      week.append(column);
    }
    weekly.append(week);
  } else {
    weekly.append(el('p', 'overview-empty', count ? 'No meeting days and times are on file for these sections.' :
      overview.semester ? 'You have no registered sections for this semester.' : 'No semester is available.'));
  }
  root.append(weekly);

  // Group each meeting type by time and room for the table, keeping one row per CRN.
  const meetingColumns = (course, kind) => {
    const groups = new Map();
    for (const meeting of course.meetings.filter(m => m.kind === kind)) {
      const key = JSON.stringify([meeting.time, meeting.room]);
      if (!groups.has(key)) groups.set(key, { time: meeting.time, room: meeting.room, days: new Set() });
      if (meeting.day) groups.get(key).days.add(meeting.day.slice(0, 3));
    }
    if (!groups.size) return [null, null, null];
    const entries = [...groups.values()];
    return [entries.map(m => [...m.days].join(', ') || '—').join('\n'),
      entries.map(m => m.time ?? '—').join('\n'), entries.map(m => m.room ?? '—').join('\n')];
  };
  const table = renderBlock({
    type: 'table',
    title: overview.semester ? `${overview.semester} schedule` : 'Semester schedule',
    columns: ['CRN', 'Title', 'Section', 'Credits', 'Level', 'Days', 'Instructor', 'Time', 'Room', 'Lab days', 'Lab time', 'Lab room'],
    rows: overview.sections.map(course => {
      const [days, time, room] = meetingColumns(course, 'Lecture');
      return [course.crn, course.title, course.section, course.credits, course.level,
        days, course.instructor, time, room, ...meetingColumns(course, 'Lab')];
    }),
  }, viewId);
  table.classList.add('overview-schedule');
  const tableHeading = table.querySelector('h3');
  tableHeading.id = 'overview-schedule';
  table.querySelector('.table-head span').textContent = `${count} ${count === 1 ? 'section' : 'sections'}`;
  if (count) {
    const wrap = table.querySelector('.table-wrap');
    wrap.tabIndex = 0;
    wrap.setAttribute('role', 'region');
    wrap.setAttribute('aria-labelledby', tableHeading.id);
    wrap.before(el('p', 'overview-note overview-scroll-hint', 'Scroll the table horizontally to see all columns.'));
    wrap.querySelectorAll('th').forEach(th => { th.scope = 'col'; });
  } else {
    table.querySelector('.empty-row').textContent = overview.semester ?
      'Registered sections for this semester will appear here.' : 'No semester is available.';
  }
  root.append(table);
  return root;
}

// Student audit: recorded progress is separated from policies the database cannot establish.
function renderDegreeAudit(audit, majorOptions) {
  const root = el('div', 'degree-audit');
  const section = (title, note = null, id = null) => {
    const box = el('section', 'audit-section');
    if (id) box.id = id;
    box.append(el('h3', 'audit-section-title', title));
    if (note) box.append(el('p', 'muted audit-note', note));
    return box;
  };
  const auditTable = (title, columns, rows, empty) => {
    const block = renderBlock({ type: 'table', title, columns, rows, note: null }, null);
    if (!rows.length) block.querySelector('.empty-row').textContent = empty;
    else {
      const wrap = block.querySelector('.table-wrap');
      wrap.tabIndex = 0;
      wrap.setAttribute('role', 'region');
      wrap.setAttribute('aria-label', title);
      wrap.querySelectorAll('th').forEach(th => { th.scope = 'col'; });
    }
    return block;
  };
  const auditStatus = (text, completed = text === 'Completed' || text === 'Credit target met') => {
    const badge = el('span', `audit-state${completed ? ' audit-state-met' : ''}`, text);
    if (text === 'In progress') badge.classList.add('audit-state-progress');
    if (text === 'Not completed') badge.classList.add('audit-state-unmet');
    return badge;
  };
  const showRequirementDetail = rule => rule.detail && (
    rule.status === 'Review needed' || rule.status === 'Rules unavailable'
    || (rule.status === 'Not completed' && (rule.course || rule.sharing_restricted))
  );
  const responsiveAuditTable = (title, columns, rows) => {
    const table = el('table', 'audit-rule-table');
    table.setAttribute('role', 'table');
    table.setAttribute('aria-label', title);
    const head = el('thead');
    const header = el('tr');
    head.setAttribute('role', 'rowgroup');
    header.setAttribute('role', 'row');
    for (const label of columns) {
      const cell = el('th', null, label);
      cell.scope = 'col';
      cell.setAttribute('role', 'columnheader');
      header.append(cell);
    }
    head.append(header);
    const body = el('tbody');
    body.setAttribute('role', 'rowgroup');
    for (const cells of rows) {
      const row = el('tr');
      row.setAttribute('role', 'row');
      for (const [index, cell] of cells.entries()) {
        cell.setAttribute('role', cell.tagName === 'TH' ? 'rowheader' : 'cell');
        const label = el('span', 'audit-rule-label', columns[index]);
        label.setAttribute('aria-hidden', 'true');
        cell.prepend(label);
        row.append(cell);
      }
      body.append(row);
    }
    table.append(head, body);
    return table;
  };
  const requirementOptions = (requirement, chooseOne = true) => {
    const choices = requirement.options.length + Number(Boolean(requirement.placement_configured));
    if (requirement.status === 'Completed' || !choices) return null;

    const needed = el('div', 'audit-rule-needed');
    needed.append(el('strong', null, 'Still needed'));
    if (chooseOne && choices > 1) needed.append(el('span', 'audit-rule-meta', ' · Choose one'));
    const options = el('ul', 'audit-rule-options');
    for (const option of requirement.options) {
      const choice = el('li');
      const rule = [`Minimum grade ${option.minimum_grade ?? 'unavailable'}`];
      if (option.status) rule.push(option.status);
      choice.append(el('span', null, option.title ? `${option.code} · ${option.title}` : option.code),
        el('span', 'audit-rule-meta', ` · ${rule.join(' · ')}`));
      if (showRequirementDetail(option) && (option.course?.crn !== requirement.course?.crn || option.detail !== requirement.detail)) {
        choice.append(el('p', 'audit-rule-meta', option.detail));
      }
      options.append(choice);
    }
    if (requirement.placement_configured) {
      const label = requirement.id === 'MATH' ? 'Math placement' : 'Writing placement';
      options.append(el('li', null, `Qualify through ${label}.`));
    }
    needed.append(options);
    return needed;
  };
  const requirementTable = (title, requirements, empty) => {
    if (!requirements.length) return el('p', 'audit-program-note audit-rule-empty', empty);

    const columns = ['Requirement', 'Status', 'Course', 'Title', 'Grade', 'Credits', 'Term'];
    const rows = requirements.map(requirement => {
      const name = el('th');
      name.scope = 'row';
      name.append(el('strong', null, requirement.name));
      if (showRequirementDetail(requirement)) name.append(el('p', 'audit-rule-meta', requirement.detail));
      const status = el('td');
      status.append(auditStatus(requirement.status));

      const evidence = requirement.course;
      const course = evidence ?? requirement;
      const fields = [course.code, course.title, evidence?.grade, course.credits, evidence?.semester];

      const options = requirementOptions(requirement);
      if (options) name.append(options);

      return [name, status, ...fields.map(value => el('td', null, String(value ?? '—')))];
    });
    return responsiveAuditTable(title, columns, rows);
  };
  const auditCourseTable = (title, courses) => {
    const rows = courses.map(course => {
      const status = el('td');
      status.append(auditStatus(course.status));
      return [status, ...[course.code, course.title, course.grade, course.credits, course.semester]
        .map(value => el('td', null, String(value ?? '—')))];
    });
    const table = responsiveAuditTable(title, ['Status', 'Course', 'Title', 'Grade', 'Credits', 'Term'], rows);
    table.classList.add('audit-liberal-table');
    return table;
  };
  const auditAccordion = (title, status) => {
    const panel = el('details', 'audit-program');
    panel.open = true;
    const summary = el('summary', 'audit-program-heading');
    summary.append(el('strong', null, title), status);
    panel.append(summary);
    return panel;
  };
  const preview = audit.preview;
  // The major picker sits at the bottom of the audit. While a preview is showing, a short note with the way
  // back stays at the top, above the preview results.
  let controls = null;
  if (Object.keys(majorOptions).length) {
    controls = section('Preview another major');
    controls.append(el('p', 'muted audit-note', 'The preview replaces your primary major and keeps any secondary major and minor.'));
    controls.append(renderBlock({ type: 'filters', filters: [
      { name: 'preview_major', label: 'Major to preview', value: preview?.major_id ?? '',
        options: [['', 'Choose a major'], ...Object.entries(majorOptions)] },
    ] }, 'degree-audit'));
    if (preview) {
      const notice = section('Previewing another major');
      notice.append(el('p', 'audit-student-name', `Previewing ${preview.major_name}. Your major hasn’t changed.`));
      const back = el('button', null, 'Back to my current audit');
      back.type = 'button';
      back.addEventListener('click', () => openView('degree-audit'));
      notice.append(back);
      root.append(notice);
    }
  }
  if (preview) {
    const addList = (container, items, render) => {
      const list = el('ul', 'audit-rule-options');
      for (const item of items) list.append(el('li', null, render(item)));
      container.append(list);
    };
    const courseUses = course => `${course.code} · ${course.title} — ${course.requirements.join(', ')}`;
    const counts = section('What still counts');
    if (preview.still_counts.length) addList(counts, preview.still_counts, courseUses);
    else counts.append(el('p', 'muted audit-note', 'No completed coursework has a mapped use in both audits.'));
    if (preview.newly_counts.length) {
      counts.append(el('p', 'audit-rule-meta', 'Newly applied in this preview'));
      addList(counts, preview.newly_counts, courseUses);
    }
    if (preview.lost_uses.length) {
      counts.append(el('p', 'audit-rule-meta', 'These courses no longer apply to the listed mapped requirements in this preview. Their earned credits stay in your total.'));
      addList(counts, preview.lost_uses, courseUses);
    }
    if (!preview.compare_liberal_arts) {
      counts.append(el('p', 'muted audit-note', 'The Liberal Arts credit cap prevents a course-by-course comparison for that requirement.'));
    }
    const needed = section('What you’d still need');
    if (preview.primary_status === 'Rules unavailable') {
      needed.append(auditStatus('Rules unavailable'));
    } else if (!preview.needed.length) {
      needed.append(el('p', 'muted audit-note', 'All listed primary major courses are complete.'));
    }
    addList(needed, [...preview.needed, ...preview.additional], rule => `${rule.name} · ${rule.status}`);
    const earned = section('Total credits earned');
    earned.append(el('p', 'audit-student-name', `${audit.credits.earned_provisional} credits`),
      el('p', 'muted audit-note', 'Provisional total from your transcript. The preview does not change it.'));
    root.append(counts, needed, earned);
  }

  const profile = section('Student Academic Profile');
  profile.append(el('p', 'audit-student-name', audit.profile.name));
  const fields = el('dl', 'audit-profile-grid');
  const majors = audit.programs.filter(p => p.kind === 'Major');
  const minors = audit.programs.filter(p => p.kind === 'Minor');
  for (const [label, value] of [
    ['Student ID', audit.profile.id], ['Student type', audit.profile.type],
    ['Academic year', audit.profile.year], ['Enrollment status', audit.profile.enrollment_status],
    [preview ? 'Degree program in preview' : 'Degree program', majors.map(p => `${p.name}${Number(p.is_primary) ? ' (primary)' : ''}`).join('; ') || 'Not on file'],
    ['Minor', minors.map(p => p.name).join('; ') || 'None declared'], ['Records checked', audit.profile.as_of],
  ]) {
    const field = el('div'); field.append(el('dt', null, label), el('dd', null, String(value))); fields.append(field);
  }
  profile.append(fields); root.append(profile);

  const credit = section('Overall Credit Progress');
  credit.classList.add('audit-overall-credit');
  credit.append(renderBlock({ type: 'stats', items: [
    { label: 'Earned Credits (Provisional)', value: audit.credits.earned_provisional },
    { label: 'Credits in Progress', value: audit.credits.in_progress },
    { label: 'Future Registered Credits', value: audit.credits.future_registered },
  ] }, null));
  root.append(credit);

  const degree = audit.degree_requirements;
  if (degree) {
    const group = section('Degree Requirements');
    const status = auditStatus(degree.status);
    const degreeNames = { 'B.S.': 'Bachelor of Science', 'B.A.': 'Bachelor of Arts',
      'M.S.': 'Master of Science', 'M.A.': 'Master of Arts' };
    const primaryMajor = majors.find(major => Number(major.is_primary));
    const program = (primaryMajor?.name ?? degree.program)?.replace(/^(B\.S\.|B\.A\.|M\.S\.|M\.A\.) /,
      (_, degreeName) => `${degreeNames[degreeName]} `);
    const panel = auditAccordion(program ?? 'Primary degree program unavailable', status);
    panel.querySelector('summary').classList.add('audit-credit-heading');
    const values = el('span', 'audit-credit-values');
    for (const [label, value] of [
      ['Credits Required', degree.credits_required],
      ['Credits Applied (Provisional)', degree.credits_applied],
    ]) {
      const field = el('span', 'audit-credit-value');
      field.append(el('span', null, label), el('strong', null, value == null ? '—' : String(value)));
      values.append(field);
    }
    status.before(values);
    if (degree.status === 'Rules unavailable') {
      const message = degree.program ? 'No credit target is configured for this degree program.'
        : 'A primary degree program is missing from the student record.';
      panel.append(el('p', 'audit-program-note audit-credit-note', message));
    }
    if (audit.review.length || audit.pending_records.length) {
      panel.append(el('p', 'audit-program-note audit-credit-note', 'See Records needing review for details.'));
    }
    const checklist = el('ul', 'audit-credit-checklist');
    const destinations = {
      'General Education': 'audit-general-education', 'Liberal Arts': 'audit-liberal-arts',
      Diversity: 'audit-diversity', Proficiency: 'audit-proficiency',
      'Major Electives': 'audit-major-electives', 'Free Electives': 'audit-free-electives',
    };
    for (const [index, requirement] of degree.checklist.entries()) {
      const item = el('li');
      const name = el('span');
      const program = audit.programs[index];
      const targetId = program ? `audit-program-${program.kind}-${program.id}` : destinations[requirement.name];
      const link = el(targetId ? 'a' : 'span', 'audit-checklist-link', requirement.name);
      if (targetId) {
        link.href = '#degree-audit';
        link.setAttribute('aria-controls', targetId);
        link.addEventListener('click', event => {
          event.preventDefault();
          const target = root.querySelector(`#${CSS.escape(targetId)}`);
          if (!target) return;
          if (target.tagName === 'DETAILS') target.open = true;
          target.querySelectorAll('details').forEach(details => { details.open = true; });
          target.tabIndex = -1;
          target.scrollIntoView({ behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
          target.focus({ preventScroll: true });
        });
      }
      name.append(link);
      if (requirement.draft) name.append(el('span', 'muted small', ' · Draft'));
      item.append(name, auditStatus(requirement.status));
      checklist.append(item);
    }
    panel.append(checklist);
    group.append(panel);
    root.append(group);
  }

  for (const [kind, programs] of [['Major', majors], ['Minor', minors]]) {
    if (kind === 'Minor' && !programs.length) continue;
    const group = section(kind === 'Major' ? 'Major Requirements' : 'Minor requirements', 'Percentages describe only each stored required-course list. Programs are checked independently; cross-program credit sharing and final degree eligibility are not established.');
    if (!programs.length) group.append(el('p', 'muted', 'No major recorded. Requirements are unavailable.'));
    for (const program of programs) {
      const card = el('details', 'audit-program'); card.open = true;
      card.id = `audit-program-${program.kind}-${program.id}`;
      const summary = el('summary', 'audit-program-heading');
      const title = el('div'); title.append(el('strong', null, program.name), el('span', 'muted small', program.id));
      const state = auditStatus(program.percent === null ? 'Rules unavailable'
        : `${program.met} of ${program.total} listed courses met · ${program.percent}%`, program.total && program.met === program.total);
      summary.append(title, state); card.append(summary);
      if (program.percent !== null) {
        const meter = el('progress', 'audit-progress'); meter.max = program.total; meter.value = program.met;
        meter.setAttribute('aria-label', `${program.name}: ${program.met} of ${program.total} listed course requirements met`); card.append(meter);
        card.append(el('p', 'muted audit-program-note', `${program.met_credits} of ${program.listed_credits} credits represented by this course list are met in records. This is not the full degree credit requirement.`));
      }
      const requirements = program.requirements.map(r => ({
        ...r,
        name: kind === 'Major' ? (r.title ?? r.code) : r.code,
        options: [{ code: r.code, minimum_grade: r.minimum_grade }],
      }));
      card.append(requirementTable(program.name, requirements, 'No requirement mappings are stored for this program. Completion is unavailable.'));
      group.append(card);
    }
    root.append(group);
  }

  if (audit.profile.type === 'Undergraduate') {
    const requirements = audit.gen_ed ?? [];
    const genEd = section('General Education Requirements',
      'Harvest Hill draft policy. Each requirement accepts one listed course at its stated minimum grade. Matches are evaluated independently and are excluded from graduation eligibility.', 'audit-general-education');
    const completed = requirements.filter(r => r.status === 'Completed').length;
    const status = auditStatus(requirements.length ? `${completed} of ${requirements.length} completed under draft rules` : 'Rules unavailable',
      requirements.length && completed === requirements.length);
    const card = auditAccordion('Undergrad Requirements', status);
    card.append(requirementTable('General Education requirements', requirements,
      'Shared undergraduate course mappings are unavailable in this database.'));
    genEd.append(card);
    root.append(genEd);
  }

  const liberal = audit.liberal_arts;
  if (liberal) {
    const group = section('Liberal Arts Requirement', null, 'audit-liberal-arts');
    const panel = auditAccordion('Liberal Arts Courses', auditStatus(liberal.status));
    if (liberal.status === 'Rules unavailable') {
      panel.append(el('p', 'audit-program-note audit-credit-note', 'A Liberal Arts credit target and eligible courses must be configured for this program.'));
    } else {
      const draft = liberal.draft ? 'Harvest Hill draft rule. ' : '';
      panel.append(el('p', 'audit-program-note audit-credit-note', draft + 'Each earned course counts once toward the Liberal Arts target. A course may also satisfy another requirement. In-progress courses are listed for planning.'));
      if (liberal.courses.length) {
        panel.append(auditCourseTable('Qualifying Liberal Arts courses', liberal.courses));
      } else {
        panel.append(el('p', 'audit-program-note', 'No qualifying completed or in-progress courses are recorded.'));
      }
    }
    group.append(panel);
    root.append(group);
  }

  if (audit.diversity) {
    const rule = audit.diversity;
    const group = section('Diversity Requirement', null, 'audit-diversity');
    const panel = auditAccordion('Diversity Courses', auditStatus(rule.status));
    if (rule.draft) panel.append(el('p', 'audit-program-note audit-credit-note', 'Harvest Hill draft rule'));
    if (rule.configured) panel.append(requirementTable('Diversity courses', [rule]));
    else panel.append(el('p', 'audit-program-note audit-credit-note', 'No Diversity course options are configured for this program.'));
    group.append(panel);
    root.append(group);
  }

  if (audit.proficiency) {
    const proficiency = audit.proficiency;
    const group = section('Proficiency Requirements', null, 'audit-proficiency');
    const panel = auditAccordion('Proficiency', auditStatus(proficiency.status));
    if (proficiency.draft) panel.append(el('p', 'audit-program-note audit-credit-note', 'Includes Harvest Hill draft rules.'));
    if (proficiency.configured) {
      const rows = proficiency.requirements.map(rule => {
        const name = el('th', null, rule.name);
        name.scope = 'row';
        const status = el('td');
        status.append(auditStatus(rule.status));
        const options = requirementOptions(rule);
        const text = rule.status === 'In progress' ? 'Coursework in progress' : rule.detail;
        const details = el('td');
        const content = el('div');
        content.append(el('div', null, text));
        if (rule.course) content.append(el('div', 'audit-rule-meta', `${rule.course.code} · ${rule.course.title}`));
        if (options) content.append(options);
        details.append(content);
        return [name, status, details];
      });
      const table = responsiveAuditTable('Proficiency requirements', ['Requirement', 'Status', 'Details'], rows);
      table.classList.add('audit-proficiency-table');
      panel.append(table);
    } else {
      panel.append(el('p', 'audit-program-note audit-credit-note', 'No proficiency courses or placement criteria are configured for this program.'));
    }
    group.append(panel);
    root.append(group);
  }

  for (const [title, electives] of [['Major Electives', audit.major_electives], ['Free Electives', audit.free_electives]]) {
    if (!electives) continue;
    const group = section(title, null, title === 'Major Electives' ? 'audit-major-electives' : 'audit-free-electives');
    const panel = auditAccordion(`${title === 'Major Electives' ? 'Major' : 'Free'} Elective Courses`, auditStatus(electives.status));
    const draft = electives.draft ? 'Harvest Hill draft rule. ' : '';
    if (!electives.configured) {
      panel.append(el('p', 'audit-program-note audit-credit-note',
        draft + (electives.detail ?? 'No elective target and course list are configured for this program.')));
    } else {
      const unit = electives.unit === 'COURSES' ? 'courses' : 'credits';
      panel.append(el('p', 'audit-program-note audit-credit-note',
        `${draft}${electives.applied} of ${electives.target} ${unit} applied · ${electives.in_progress} ${unit} in progress`));
      if (electives.courses.length) panel.append(auditCourseTable(`${title} coursework`, electives.courses));
      const options = requirementOptions(electives, electives.choose_one);
      if (options) {
        options.classList.add('audit-program-note', 'audit-credit-note');
        panel.append(options);
      }
      if (title === 'Free Electives' && electives.eligible_not_applied.length) {
        panel.append(el('p', 'audit-program-note audit-credit-note', 'Eligible but not applied'));
        panel.append(auditCourseTable('Eligible Free Electives not applied', electives.eligible_not_applied));
      }
      if (title === 'Free Electives' && electives.excluded.length) {
        const excluded = el('ul', 'audit-program-note audit-rule-options');
        for (const option of electives.excluded) {
          excluded.append(el('li', null, `${option.code} · ${option.title} — ${option.detail}`));
        }
        panel.append(el('p', 'audit-program-note audit-credit-note', 'Excluded courses'), excluded);
      }
    }
    group.append(panel);
    root.append(group);
  }

  const current = section('Courses currently in progress', 'Only ungraded enrollments in semesters that have started and have not ended appear here. These courses do not satisfy completed requirements.');
  const enrollmentRows = list => list.map(c => [c.code, c.title, c.credits, c.semester]);
  const enrollmentColumns = ['Course', 'Title', 'Credits', 'Semester'];
  current.append(auditTable('Current courses', enrollmentColumns, enrollmentRows(audit.in_progress), 'No current ungraded enrollments are recorded.'));
  current.append(auditTable('Future registrations', enrollmentColumns, enrollmentRows(audit.future_registered), 'No future registrations are recorded.'));
  root.append(current);

  const outstanding = section('Outstanding Graduation Requirements', 'Graduation eligibility is unavailable. The list below identifies unmet stored major/minor course requirements only; other graduation rules still require confirmation.');
  outstanding.append(auditTable('Unmet stored course requirements', ['Program', 'Type', 'Course', 'Minimum grade', 'Status', 'Details'],
    audit.outstanding.map(r => [r.program, r.kind, r.code, r.minimum_grade, r.status, r.detail ?? '—']),
    'No unmet entries in the stored course lists. This does not establish graduation eligibility.'));
  outstanding.append(el('p', 'muted audit-note', 'Graduation review requires approved Gen Ed, Diversity, Proficiency, credit targets, electives, catalog-year rules, GPA, residency, repeat and transfer policies, substitutions, waivers, and any graduate thesis requirements.'));
  root.append(outstanding);

  if (audit.pending_records.length || audit.review.length) {
    const review = section('Records needing review', 'These records are shown for clarification, without changing student data.');
    review.append(auditTable('Record checks', ['Course / program', 'Semester', 'Reason'], [
      ...audit.review.map(r => [r.code ?? '—', r.semester ?? '—', r.reason]),
      ...audit.pending_records.map(r => [r.code, r.semester, r.status]),
    ], 'No record checks are pending.')); root.append(review);
  }
  const history = el('details', 'audit-section audit-history');
  history.append(el('summary', 'audit-section-title', `Academic history · ${audit.credits.transcript_attempts} attempts · ${audit.credits.repeated_courses} repeated courses`));
  history.append(el('p', 'muted audit-note', 'All transcript attempts are preserved. A repeated passing course contributes credits once; the highest recognized consistent grade is compared with each stored requirement minimum. Unknown grades need review.'));
  const historyRows = list => list.map(h => [h.code, h.title, h.credits, h.grade, h.semester, h.result]);
  const historyColumns = ['Course', 'Title', 'Credits', 'Grade', 'Semester', 'Record result'];
  history.append(auditTable('Transcript coursework', historyColumns, historyRows(audit.history), 'No academic history is recorded. A zero provisional total does not establish that no credits were earned elsewhere.'));
  history.append(auditTable('Other Academic Coursework', historyColumns, historyRows(audit.other_coursework), 'No transcript coursework outside the stored major/minor course lists is recorded.'));
  history.append(el('p', 'muted audit-note', 'General Education and Liberal Arts matches appear in their own sections. Elective allocation requires approved rules.'));
  root.append(history);
  if (controls) root.append(controls);
  return root;
}

function renderFlash({ ok, message, heading }) {
  const box = el('div', ok ? 'flash ok' : 'flash err');
  box.append(el('strong', null, heading || (ok ? 'Done' : 'Not allowed')));
  if (typeof message === 'string' && message.includes('\n')) {
    const list = el('ul');
    for (const item of message.split('\n')) list.append(el('li', null, item));
    box.append(list);
  } else {
    box.append(el('span', null, message));
  }
  return box;
}

// Runs a database action, then reloads the page with the result on top.
async function runAction(endpoint, body) {
  const res = await fetch(`/api/actions/${endpoint}`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(body),
  });
  if (res.status === 401) return showLogin();
  const data = await res.json();
  if (res.ok && endpoint === 'complete-password-change') {
    showLogin();
    message.replaceChildren(el('div', 'notice', data.message));
    return;
  }
  await openView(currentView, currentParams, res.ok ? { ok: true, message: data.message } : { ok: false, message: data.error }, 'replace');
  document.querySelector('.content').scrollIntoView({ behavior: 'smooth' });
}

function el(tag, className, text) {
  const e = document.createElement(tag);
  if (className) e.className = className;
  if (text !== undefined) e.textContent = text;
  return e;
}

// onFilter: what a filter change does. By default it reloads the dashboard page with the new values.
function renderIRBlock(block) {
  const card = el('section', 'table-card ir-card');
  if (block.type === 'ir-note') {
    const note=el(block.compact ? 'details' : 'section','ir-note');
    note.append(el(block.compact ? 'summary' : 'h3',null,block.title),el('p',null,block.message));
    return note;
  }
  if (block.type === 'ir-links') {
    const links = el('div', 'ir-links');
    for (const link of block.links) { const a=el('a','row-action secondary',link.label);a.href='#'+link.id;links.append(a); }
    card.append(links);return card;
  }
  if (block.type === 'ir-export') {
    card.append(el('p','muted',block.note));
    if(block.enabled){const a=el('a','row-action','Download aggregate CSV');a.href=block.href;card.append(a);}
    else card.append(el('p',null,'CSV unavailable until the disclosure policy is configured.'));
    return card;
  }
  card.append(el('h3',null,block.title));
  const list=el('div','ir-chart');list.setAttribute('role','list');
  const max=Math.max(1,...block.series.filter(s=>typeof s.value==='number').map(s=>s.value));
  for(const item of block.series){const row=el('div','ir-chart-row');row.setAttribute('role','listitem');
    row.append(el('span','ir-chart-label',item.label),el('strong','ir-chart-value',String(item.value)));
    const track=el('div','ir-chart-track');track.setAttribute('aria-hidden','true');
    if(typeof item.value==='number'){const bar=el('span','ir-chart-bar');bar.style.width=(100*item.value/max)+'%';track.append(bar);}
    row.append(track);list.append(row);
  }card.append(list,el('p','muted small','Chart uses the same released values as its reporting table; protected values are not plotted.'));return card;
}

function renderBlock(block, viewId, onFilter = (params) => openView(viewId, params)) {
  if (block.type?.startsWith('ir-')) return renderIRBlock(block);
  if (block.type === 'student-overview') return renderStudentOverview(block, viewId);
  if (block.type === 'degree-audit') return renderDegreeAudit(block.audit, block.major_options ?? {});
  if (block.type === 'stats') {
    const grid = el('div', 'stats');
    for (const item of block.items) {
      const card = el('div', 'stat');
      card.append(el('span', 'stat-label', item.label), el('strong', 'stat-value', String(item.value)));
      grid.append(card);
    }
    return grid;
  }
  if (block.type === 'message') return renderFlash(block);

if (block.type === 'empty-major') {
  const card = el('div', 'major-empty');

  const icon = el('div', 'major-empty-icon', '🎓');

  const title = el(
    'h3',
    null,
    'Find courses in your area of interest'
  );

  const description = el(
    'p',
    'muted',
    block.message
  );

  card.append(icon, title, description);

  return card;
}

  if (block.type === 'mail') return renderMail(block.messages);
  if (block.type === 'filters') {
    const bar = el('div', 'filters');
    for (const f of block.filters) {
      const label = el('label', null, f.label);
      const select = el('select');
      select.name = f.name;
      for (const [value, text] of f.options) {
        const o = el('option', null, text);
        o.value = value;
        o.selected = value === f.value;
        select.append(o);
      }
      select.addEventListener('change', () => {
        const params = Object.fromEntries([...bar.querySelectorAll('select')].map((s) => [s.name, s.value]));
        if(viewId === 'ir-reports' && f.name === 'report') {
          if(!['courses','outcomes'].includes(params.report)) params.dept = '';
          if(params.report !== 'courses') params.course = '';
        }
        if(['course-analytics','ir-reports','enrollment-counts'].includes(viewId) && f.name === 'dept' && 'course' in params) params.course = '';
        onFilter({ ...block.params, ...params });
      });
      label.append(select);
      bar.append(label);
    }
    if (block.clearParams) {
      const clear = el('button', 'row-action secondary schedule-filter-reset', 'Clear filters');
      clear.type = 'button';
      clear.disabled = block.clearDisabled;
      clear.addEventListener('click', () => onFilter(block.clearParams));
      bar.append(clear);
    }
    return bar;
  }
  if (block.type === 'form') {
    const card = el('form', 'table-card form-card');
    card.append(el('h3', null, block.title));
    const grid = el('div', 'form-grid');
    for (const f of block.fields) {
      const label = el('label', null, f.label);
      if (f.type === 'hidden') label.style.display = 'none';
      let input;
      if (f.options) {
        input = el('select');
        for (const [value, text] of f.options) {
          const o = el('option', null, text);
          o.value = value;
          o.selected = value === f.value;
          input.append(o);
        }
        // Some choices reload the form, e.g. the semester (teaching loads depend on it) or the type of user.
        if (f.reload) input.addEventListener('change', () => {
          const values = f.keepOnReload ? Object.fromEntries(new FormData(card)) : {};
          openView(viewId, { ...values, [f.reload]: input.value });
        });
      } else {
        input = el('input');
        input.type = f.type || 'text';
        if (f.min !== undefined) input.min = f.min;
        if (f.max !== undefined) input.max = f.max;
        if (f.step !== undefined) input.step = f.step;
        if (f.maxLength !== undefined) input.maxLength = f.maxLength;
        input.value = f.value;
        if (f.placeholder) input.placeholder = f.placeholder;
        if (f.type === 'password') input.autocomplete = 'new-password';
      }
      if (f.required) input.required = true;
      if (block.disabled && !f.reload) input.disabled = true;
      input.name = f.name;
      label.append(input);
      grid.append(label);
    }
    const button = el('button', 'primary', block.submit);
    button.type = 'submit';
    button.disabled = Boolean(block.disabled);
    card.append(grid);
    if (block.note) card.append(el('p', 'muted small', block.note));
    const preview = block.preview ? el('button', null, block.preview) : null;
    if (preview) {
      preview.type = 'submit';
      const actions = el('div', 'filters');
      actions.append(button, preview);
      card.append(actions);
    } else {
      card.append(button);
    }
    card.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (block.disabled) return;
      button.disabled = true;
      if (preview) preview.disabled = true;
      const body = Object.fromEntries(new FormData(card));
      // A search form only reloads the page with its values; other forms change the database.
      if (block.method === 'view') return openView(viewId, body);
      // Only forms that ask for it keep their values after saving (never passwords).
      if (block.keep) currentParams = { semester: body.semester_ID, ...body };
      await runAction(block.endpoint, preview && e.submitter === preview ? { ...body, check_only: true } : body);
    });
    return card;
  }

  // Public course browser: expandable course cards
  if (block.type === 'course-cards') {
    const container = el('div', 'course-card-list');

    const heading = el('h3', null, block.title);
    container.append(heading);

    for (const course of block.courses) {
      const card = el('details', 'course-card');

      const summary = el('summary', 'course-card-summary');

      const info = el('div', 'course-card-info');

      info.append(
        el('strong', null,
          `${course.code} — ${course.title}`),
        el('span', 'muted small',
          `${course.level} · ${course.credits} credits · ${course.sections.length} section(s)`)
      );

      summary.append(info);
      card.append(summary);

      const sections = el('div', 'course-card-sections');

      for (const section of course.sections) {
        const item = el('div', 'course-section');

        item.append(
          el('strong', null, `Section ${section.section}`),
          el('p', null, `CRN: ${section.crn}`),
          el('p', null, `Schedule: ${section.days} · ${section.time}`),
          el('p', null, `Instructor: ${section.instructor}`),
          el('p', null, `Room: ${section.room}`)
        );

  const openSeats = Number(section.seats);

  const availability = el(
  'span',
  openSeats > 0 ? 'seat-available' : 'seat-full',
  openSeats > 0
    ? `${openSeats} seats available`
    : 'Full'
);

item.append(availability);
        if (section.labDays && section.labDays !== '—') {
          item.append(
            el('p', null,
              `Lab: ${section.labDays} · ${section.labTime} · ${section.labRoom}`)
          );
        }

        sections.append(item);
      }

      card.append(sections);
      container.append(card);
    }

    return container;
  }

  if (block.layout === 'registration') return renderRegistrationTable(block, onFilter);

  // table
  const card = el('div', 'table-card');
  const head = el('div', 'table-head');
  head.append(el('h3', null, block.title), el('span', 'muted small', `${block.rows.length} row${block.rows.length === 1 ? '' : 's'}`));
  card.append(head);
  if (block.note) card.append(el('p', 'muted small note', block.note));
  if (!block.rows.length) {
    const empty = el('p', 'muted empty-row');
    empty.append(el('span', null, block.empty?.text ?? block.emptyText ?? 'Nothing to show.'));
    if (block.empty?.button) {
      const button = el('button', 'row-action secondary', block.empty.button);
      button.type = 'button';
      button.addEventListener('click', () => onFilter(block.empty.params));
      empty.append(' ', button);
    }
    card.append(empty);
    return card;
  }
  const wrap = el('div', 'table-wrap');
  const table = el('table');
  const tr = el('tr');
  for (const [column, c] of block.columns.entries()) {
    const th = el('th', null, block.sortable ? null : c);
    if (block.sortable) {
      th.setAttribute('scope', 'col'); th.setAttribute('aria-sort', 'none');
      const sort = el('button', 'ir-sort', c + ' ↕'); sort.type = 'button';
      sort.setAttribute('aria-label', 'Sort by ' + c);
      sort.addEventListener('click', () => {
        const ascending = th.getAttribute('aria-sort') !== 'ascending';
        [...tr.children].forEach(h => h.setAttribute('aria-sort', 'none'));
        th.setAttribute('aria-sort', ascending ? 'ascending' : 'descending');
        const rows = [...body.rows];
        rows.sort((a,b) => {
          const x=a.cells[column].textContent,y=b.cells[column].textContent;
          const withheld = value => ['Protected', 'Withheld for privacy'].includes(value);
          if(withheld(x)||withheld(y))return x===y?0:withheld(x)?1:-1;
          const numeric = /^-?\d+(?:\.\d+)?%?$/;
          const order = numeric.test(x) && numeric.test(y) ? Number(x.replace('%','')) - Number(y.replace('%','')) : x.localeCompare(y,undefined,{numeric:true,sensitivity:'base'});
          return (ascending?1:-1)*order;
        }); rows.forEach(row => body.append(row));
      }); th.append(sort);
    }
    tr.append(th);
  }
  if (block.action) tr.append(el('th'));
  const keyIndex = block.action ? block.columns.indexOf(block.action.column) : -1;
  table.append(el('thead'));
  table.tHead.append(tr);
  const body = el('tbody');
  for (const row of block.rows) {
    const r = el('tr');
    for (const [index, value] of row.entries()) {
      // A linked column (e.g. Student ID on the roster) opens the same page with that row's value.
      if (block.link && block.columns[index] === block.link.column && value !== null) {
        const td = el('td');
        const params = { [block.link.param]: String(value) };
        const a = el('a', 'table-link', String(value));
        a.href = `#${viewId}?${new URLSearchParams(params)}`;
        a.setAttribute('aria-label', `${block.link.label} ${value}`);
        a.addEventListener('click', (e) => { e.preventDefault(); onFilter(params); });
        td.append(a);
        r.append(td);
        continue;
      }
      r.append(el('td', block.columns[index] === 'Requirement match' ? 'requirement-match' : null,
        value === null ? '—' : String(value)));
    }
    if (block.action) {
      const td = el('td');
      // A per-row choice (e.g. Present/Absent, or a letter grade) sent alongside the action's
      // key column. Defaults to this row's own value in `defaultColumn`, when that's one of the
      // choices, else the first option.
      let picker = null;
      if (block.action.select) {
        picker = el('select', 'row-picker');
        picker.name = block.action.select.name;
        picker.disabled = Boolean(block.action.disabled);
        const defaultIndex = block.action.select.defaultColumn ? block.columns.indexOf(block.action.select.defaultColumn) : -1;
        const rowDefault = defaultIndex >= 0 ? row[defaultIndex] : null;
        for (const [value, text] of block.action.select.options) {
          const o = el('option', null, text);
          o.value = value;
          o.selected = value === rowDefault;
          picker.append(o);
        }
        if (!block.action.select.options.some(([value]) => value === rowDefault)) picker.selectedIndex = 0;
        td.append(picker);
      }
      const btn = el('button', `row-action ${block.action.style || ''}`, block.action.label);
      btn.type = 'button';
      btn.disabled = Boolean(block.action.disabled);
      btn.addEventListener('click', () => {
        if (block.action.disabled) return;
        if (block.action.confirm && !window.confirm(block.action.confirm)) return;
        btn.disabled = true;
        const body = { [block.action.field || block.action.column]: row[keyIndex], ...(block.action.extra || {}) };
        if (picker) body[picker.name] = picker.value;
        runAction(block.action.endpoint, body);
      });
      td.append(btn);
      r.append(td);
    }
    body.append(r);
  }
  table.append(body);
  wrap.append(table);
  card.append(wrap);
  return card;
}

// Register-only grouping; API columns and the shared Add validator remain authoritative.
function renderRegistrationTable(block, onFilter) {
  if (block.courseGroups) return renderRegistrationCourses(block, onFilter);
  const card = el('section', 'table-card registration-table');
  const head = el('div', 'table-head');
  head.append(el('h3', null, block.title), el('span', 'muted small', `${block.rows.length} section${block.rows.length === 1 ? '' : 's'}`));
  card.append(head);
  if (block.note) card.append(el('p', 'muted small note', block.note));
  if (!block.rows.length) {
    const empty = el('p', 'muted empty-row');
    empty.append(el('span', null, block.empty?.text ?? block.emptyText ?? 'Nothing to show.'));
    if (block.empty?.button) {
      const button = el('button', 'row-action secondary', block.empty.button);
      button.type = 'button'; button.addEventListener('click', () => onFilter(block.empty.params));
      empty.append(' ', button);
    }
    card.append(empty); return card;
  }
  const sectionOnly = Boolean(block.groupedCourse);
  const offered = !sectionOnly && block.columns.includes('Prerequisites');
  const lastColumn = block.action ? 'Registration' : 'Reason / Restriction';
  const headers = sectionOnly ? ['Section', 'Meetings', 'Open seats', lastColumn] : offered ? ['Course', 'Meetings', 'Open seats', 'Prerequisites', 'Requirement match', lastColumn] : ['Course', 'Meetings', 'Registration'];
  const table = el('table'); table.setAttribute('aria-label', block.title);
  const thead = el('thead'), heading = el('tr');
  for (const label of headers) { const th = el('th', null, label); th.scope = 'col'; heading.append(th); }
  thead.append(heading); table.append(thead);
  const tbody = el('tbody');
  for (const row of block.rows) {
    const value = name => { const at = block.columns.indexOf(name); return at < 0 ? null : row[at]; };
    const tr = el('tr'); tr.dataset.crn = String(value('CRN'));
    const cells = headers.map(label => { const td = el('td'); td.dataset.label = label; tr.append(td); return td; });
    const course = cells[0]; course.id = `registration-course-${value('CRN')}`;
    if (sectionOnly) {
      course.append(el('strong', null, `Section ${value('Section') ?? '—'}`), el('span', 'registration-meta', `CRN ${value('CRN')}`));
    } else {
    course.append(el('strong', 'registration-code', value('Course') || value('Title')), el('span', 'registration-title', value('Title')));
    course.append(el('span', 'registration-meta', `CRN ${value('CRN')} · Section ${value('Section') ?? '—'} · ${value('Credits') ?? '—'} credits`));
    if (value('Level')) course.append(el('span', 'registration-meta', `Minimum standing: ${value('Level')}`));
    if (value('Planning suggestion')) course.append(el('span', 'registration-meta', value('Planning suggestion')));
    }
    const meeting = (label, days, time, room) => {
      const group = el('div', 'registration-meeting');
      group.append(el('strong', null, label));
      const fields = el('dl', 'registration-meeting-fields');
      for (const [name, value] of [['Days', days], ['Time', time], ['Location', room]]) {
        fields.append(el('dt', null, name), el('dd', null, value || 'Not scheduled'));
      }
      group.append(fields);
      cells[1].append(group);
    };
    meeting('Lecture', value('Days'), value('Time'), value('Room'));
    if (value('Lab time') || value('Lab days') || value('Lab room')) meeting('Lab', value('Lab days'), value('Lab time'), value('Lab room'));
    if (value('Instructor')) cells[1].append(el('span', 'registration-meta', `Instructor: ${value('Instructor')}`));
    if (sectionOnly) cells[2].append(el('span', Number(value('Open seats')) === 0 ? 'registration-full' : null, value('Open seats') ?? '—'));
    if (offered) {
      cells[2].append(el('span', Number(value('Open seats')) === 0 ? 'registration-full' : null, value('Open seats') ?? '—'));
      cells[3].append(el('span', 'registration-prerequisites', value('Prerequisites') === '—' ? 'None' : value('Prerequisites')));
      cells[4].classList.add('requirement-match');
      if (value('Requirement match')) {
        for (const label of value('Requirement match').split('; ')) {
          const match = block.requirementMatchesByCourse?.[value('Course')]?.find(item => item.label === label);
          cells[4].append(renderRegistrationMatch(match, label));
        }
      } else cells[4].append(el('span', 'muted', 'Requirement match unavailable'));
    }
    const action = cells.at(-1);
    const rowAction = !block.sectionEligibility || block.sectionEligibility[String(value('CRN'))] ? block.action : null;
    if (rowAction) {
      const button = el('button', `row-action ${rowAction.style || ''}`, rowAction.label);
      button.type = 'button'; button.disabled = Boolean(rowAction.disabled);
      button.setAttribute('aria-describedby', [course.id, block.groupLabelId].filter(Boolean).join(' '));
      button.addEventListener('click', () => {
        if (rowAction.disabled || button.disabled) return;
        if (rowAction.confirm && !window.confirm(rowAction.confirm)) return;
        button.disabled = true;
        runAction(rowAction.endpoint, { [rowAction.field || rowAction.column]: value(rowAction.column), ...(rowAction.extra || {}) });
      });
      action.append(button);
    } else {
      const reasons = block.restrictions?.[String(value('CRN'))];
      if (reasons?.length) {
        const summaries = el('ul', 'registration-reasons');
        summaries.append(el('li', 'registration-restriction', reasons[0].summary));
        action.append(summaries);
        const details = el('details', 'registration-restriction-details');
        const summary = el('summary', null, reasons.length > 1 ? `Full explanation (${reasons.length} restrictions)` : 'Full explanation');
        summary.setAttribute('aria-label', `Full explanation for ${value('Course')}, CRN ${value('CRN')}`);
        details.append(summary);
        for (const reason of reasons) {
          const group = el('div', 'registration-reason-detail');
          group.append(el('strong', null, reason.summary), el('p', reason.explanation === value('Reason') ? 'registration-api-reason' : null, reason.explanation));
          if (reason.prerequisites?.length) {
            group.append(el('strong', null, 'Prerequisites needed'));
            const list = el('ul', 'registration-needed');
            for (const item of reason.prerequisites) list.append(el('li', null, `${item.id} · ${item.title} (grade ${item.min} or better)`));
            group.append(list);
          }
          details.append(group);
        }
        // Keep the server's exact current refusal accessible even when several checks apply.
        if (!reasons.some(reason => reason.explanation === value('Reason'))) {
          details.append(el('p', 'registration-api-reason', value('Reason')));
        }
        action.append(details);
      } else action.append(el('span', 'registration-restriction', value('Reason') || 'Registration unavailable'));
    }
    tbody.append(tr);
  }
  table.append(tbody); card.append(table); return card;
}

// Labels describe possible contribution; approval is always disclosed separately.
function renderRegistrationMatch(match, fallback = '') {
  const text = match?.label || fallback;
  const value = el('span', text ? `registration-match ${match?.draft ? 'is-draft' : 'is-confirmed'}` : 'registration-no-match');
  value.append(el('span', 'registration-match-label', text || 'Requirement match unavailable'));
  if (match?.draft) {
    const explanation = 'Provisional: this mapping has not been academically approved and does not establish graduation eligibility.';
    const badge = el('span', 'registration-provisional', 'Provisional');
    badge.tabIndex = 0; badge.setAttribute('role', 'note');
    badge.title = explanation; badge.setAttribute('aria-label', explanation);
    value.append(badge);
  }
  return value;
}

function renderRegistrationShared(group) {
  const shared = el('dl', 'registration-shared');
  const prereq = el('div'); prereq.append(el('dt', null, 'Prerequisites'));
  const evidence = el('dd', 'registration-prerequisites');
  if (!group.prerequisitesKnown) evidence.append(el('span', 'muted', 'Prerequisite information unavailable'));
  else if (!group.prerequisiteDetails.length) evidence.append(el('span', 'muted', 'None'));
  else for (const rule of group.prerequisiteDetails) {
    const line = el('div', 'registration-prerequisite-rule');
    line.append(el('span', null, `${rule.code} · ${rule.title || 'Catalog title unavailable'}`), el('span', `registration-rule-state ${rule.met ? 'is-met' : 'is-needed'}`, rule.met ? 'Met' : 'Not met'));
    line.append(el('small', 'registration-grade', `Minimum grade: ${rule.minimum_grade || 'Rules unavailable'}`));
    evidence.append(line);
  }
  prereq.append(evidence);
  shared.append(prereq);
  if (group.matches?.length > 1) {
    const alternatives = el('div', 'registration-additional-matches');
    const more = el('details', 'registration-other-matches');
    more.append(el('summary', null, `Other possible matches (${group.matches.length - 1})`));
    const list = el('ul');
    for (const option of group.matches.slice(1)) { const item = el('li'); item.append(renderRegistrationMatch(option)); list.append(item); }
    more.append(list); alternatives.append(more); shared.append(alternatives);
  }
  return shared;
}

// One native accordion per course, with its actual section-level eligibility.
function renderRegistrationCourses(block, onFilter) {
  const card = el('section', 'table-card registration-course-list');
  const groups = block.courseGroups;
  const total = groups.reduce((n, group) => n + group.rows.length, 0);
  const head = el('div', 'table-head');
  head.append(el('h3', null, block.title), el('span', 'muted small', `${groups.length} courses · ${total} sections`));
  card.append(head);
  if (block.note) card.append(el('p', 'muted small note', block.note));
  if (!groups.length) return renderRegistrationTable({ ...block, courseGroups: undefined, rows: [] }, onFilter);
  for (const [index, group] of groups.entries()) {
    const details = el('details', 'registration-course-group'); details.dataset.course = group.code;
    details.open = Boolean(block.action && index === 0);
    const summary = el('summary', 'registration-course-summary'); summary.id = `registration-group-${group.code}`;
    const identity = el('span', 'registration-course-identity');
    identity.append(el('strong', 'registration-code', group.code), el('span', 'registration-title', group.title));
    identity.append(el('span', 'registration-course-meta', `${group.credits ?? '—'} credits${group.available ? '' : ` · ${group.rows.length} section${group.rows.length === 1 ? '' : 's'}`}`));
    const requirements = el('span', 'registration-course-requirements');
    requirements.append(renderRegistrationMatch(group.matches?.[0], group.match || ''));
    const state = el('span', 'registration-course-state');
    if (group.available) {
      const availability = group.blocked ? `${group.available} of ${group.rows.length} sections available` : `${group.available} section${group.available === 1 ? '' : 's'} available`;
      state.append(el('strong', 'registration-available', availability));
      if (group.blocked) state.append(el('small', 'muted', `${group.blocked} restricted`));
    } else {
      const primary = [...new Set(Object.values(group.restrictions).map(reasons => reasons[0]?.summary).filter(Boolean))];
      state.append(el('span', 'registration-primary-reason', primary.join(' · ') || 'Registration restricted'));
    }
    summary.append(identity, requirements, state); details.append(summary);
    const content = el('div', 'registration-course-content'); content.append(renderRegistrationShared(group));
    if (group.level) content.append(el('p', 'registration-meta', `Minimum standing: ${group.level}`));
    const sections = renderRegistrationTable({ type: 'table', title: 'Sections', layout: 'registration', groupedCourse: true, groupLabelId: summary.id, columns: group.columns, rows: group.rows, sectionEligibility: group.sectionEligibility, restrictions: group.restrictions, action: block.action }, onFilter);
    sections.classList.add('registration-section-table'); content.append(sections); details.append(content); card.append(details);
  }
  return card;
}

document.getElementById('nav').addEventListener('click', (e) => {
  const a = e.target.closest('a[data-view]');
  if (!a) return;
  e.preventDefault();
  const params = dashboardPage.dataset.role === 'StatDept' && statAnalyticsViews.includes(a.dataset.view)
    ? Object.fromEntries(new URLSearchParams(a.hash.split('?')[1] || '')) : {};
  openView(a.dataset.view, params);
});

function showLogin() {
  clearStatReference();
  dashboardPage.hidden = true;
  welcomePage.hidden = true;
  loginPage.hidden = false;
  showAuthView('login-view');
  form.reset();
  setLoginRole(form.role.dataset.chosen);
  message.innerHTML = '';
  history.replaceState(null, '', location.pathname);
}

form.addEventListener('submit', async (e) => {
  e.preventDefault();
  const button = form.querySelector('button[type=submit]');
  button.disabled = true;
  message.innerHTML = '';
  try {
    const res = await fetch('/api/login', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ email: form.email.value, password: form.password.value, role: form.role.value }),
    });
    const data = await res.json();
    if (!res.ok) {
      const box = document.createElement('div');
      box.className = 'error';
      box.textContent = data.error;
      // After 3 failed attempts (or a locked account) offer a password reset.
      if (data.canReset) {
        const link = el('a', 'reset-link', 'Forgot your password? Reset it');
        link.href = '#';
        link.style.display = 'block';
        link.addEventListener('click', (ev) => { ev.preventDefault(); openReset(form.email.value); });
        box.append(link);
      }
      message.appendChild(box);
      form.password.value = '';
    } else {
      showDashboard(data.user);
    }
  } finally {
    button.disabled = false;
  }
});

// Test-account buttons pick the account type, fill in the form and sign in
document.querySelectorAll('[data-email]').forEach((b) => b.addEventListener('click', () => {
  setLoginRole(b.dataset.role);
  form.email.value = b.dataset.email;
  form.password.value = 'Campus123!';
  form.requestSubmit();
}));

// ---------- Account type ("Sign in as"), remembered in this browser ----------
function setLoginRole(role) {
  form.role.value = ['Student', 'Faculty', 'Admin', 'StatDept'].includes(role) ? role : 'Student';
  form.role.dataset.chosen = form.role.value;
  try { localStorage.setItem('campus-connect-role', form.role.value); } catch { /* the page works without saving the choice */ }
}
document.getElementById('role-select').addEventListener('change', (e) => {
  setLoginRole(e.target.value);
  message.replaceChildren();
});
let savedRole = 'Student';
try { savedRole = localStorage.getItem('campus-connect-role') || 'Student'; } catch { /* no saved choice */ }
setLoginRole(savedRole);

document.getElementById('logout').addEventListener('click', async () => {
  await fetch('/api/logout', { method: 'POST' });
  showWelcome();
});

// ---------- Switching between sign in and password reset ----------
const authViews = ['login-view', 'reset-view', 'code-view', 'newpass-view', 'mail-view', 'recovery-email-view'];
function showAuthView(id) {
  for (const v of authViews) document.getElementById(v).hidden = v !== id;
}
document.querySelectorAll('[data-show]').forEach((a) => a.addEventListener('click', (e) => {
  e.preventDefault();
  showAuthView(a.dataset.show);
}));

function showBox(target, kind, text) {
  target.replaceChildren(el('div', kind, text));
}

// ---------- Password reset: email a code, enter it (or open the emailed link), choose a new password ----------
async function postJson(url, body) {
  const res = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
  return [res.ok, await res.json()];
}
// Runs a form's request with its button disabled; shows an error in box, or calls done(data).
function onSubmit(formEl, box, send, done) {
  formEl.addEventListener('submit', async (e) => {
    e.preventDefault();
    const button = formEl.querySelector('button[type=submit]');
    button.disabled = true;
    box.replaceChildren();
    try {
      const [ok, data] = await send(Object.fromEntries(new FormData(formEl)));
      if (!ok) return showBox(box, 'error', data.error);
      await done(data);
    } finally {
      button.disabled = false;
    }
  });
}

const resetForm = document.getElementById('reset-form');
const codeForm = document.getElementById('code-form');
const newpassForm = document.getElementById('newpass-form');
let resetLogin = '';
function openReset(login) {
  resetForm.reset();
  document.getElementById('reset-message').replaceChildren();
  resetForm.login.value = login;
  showAuthView('reset-view');
  resetForm.login.focus();
}
function showCodeStep(sentMessage) {
  codeForm.reset();
  codeForm.login.value = resetLogin;
  document.getElementById('code-sent').textContent = `${sentMessage} It works for 15 minutes.`;
  document.getElementById('code-message').replaceChildren();
  showAuthView('code-view');
  (resetLogin ? codeForm.code : codeForm.login).focus();
}
document.getElementById('have-code').addEventListener('click', (e) => {
  e.preventDefault();
  resetLogin = form.email.value;
  showCodeStep('Enter the 6-digit code from your password-reset email.');
});
function showNewPasswordStep(note) {
  newpassForm.reset();
  document.getElementById('newpass-for').textContent = note;
  document.getElementById('newpass-message').replaceChildren();
  showAuthView('newpass-view');
  newpassForm.password.focus();
}

onSubmit(resetForm, document.getElementById('reset-message'), (body) => postJson('/api/reset/request', body), (data) => {
  resetLogin = resetForm.login.value;
  showCodeStep(data.message);
});
document.getElementById('resend-code').addEventListener('click', async (e) => {
  e.preventDefault();
  const [ok, data] = await postJson('/api/reset/request', { login: resetLogin });
  if (!ok) return showBox(document.getElementById('code-message'), 'error', data.error);
  showCodeStep(`A new code was sent. ${data.message}`);
});
onSubmit(codeForm, document.getElementById('code-message'), (body) => postJson('/api/reset/verify', body), () => {
  resetLogin = codeForm.login.value;
  showNewPasswordStep('Code accepted. At least 8 characters, with a letter and a number.');
});
onSubmit(newpassForm, document.getElementById('newpass-message'), (body) => postJson('/api/reset/complete', body), (data) => {
  showAuthView('login-view');
  form.reset();
  setLoginRole(form.role.dataset.chosen);
  form.email.value = resetLogin;
  message.replaceChildren(el('div', 'notice', data.message));
  history.replaceState(null, '', '#login');
  form.password.focus();
});

// Recovery information never asks for ID/DOB or opens an unauthenticated inbox.
document.getElementById('open-mail').addEventListener('click', (e) => {
  e.preventDefault();
  showAuthView('mail-view');
});

// A student who cannot reach their campus inbox (e.g. a locked account) submits a personal
// email here for an admin to review; it carries no code or password reset by itself.
const recoveryEmailForm = document.getElementById('recovery-email-form');
document.getElementById('submit-recovery-email').addEventListener('click', (e) => {
  e.preventDefault();
  recoveryEmailForm.reset();
  document.getElementById('recovery-email-message').replaceChildren();
  recoveryEmailForm.login.value = resetForm.login.value;
  showAuthView('recovery-email-view');
  (recoveryEmailForm.login.value ? recoveryEmailForm.email : recoveryEmailForm.login).focus();
});
onSubmit(recoveryEmailForm, document.getElementById('recovery-email-message'), (body) => postJson('/api/reset/recovery-email', body), (data) => {
  showBox(document.getElementById('recovery-email-message'), 'notice', data.message);
  recoveryEmailForm.reset();
});

// The emailed link (#reset?token=...) skips the code and goes straight to choosing a new password.
async function openResetLink(token) {
  dashboardPage.hidden = true;
  welcomePage.hidden = true;
  loginPage.hidden = false;
  const [ok, data] = await postJson('/api/reset/verify', { token });
  if (!ok) {
    showAuthView('reset-view');
    showBox(document.getElementById('reset-message'), 'error', data.error);
    return;
  }
  resetLogin = data.email || '';
  showNewPasswordStep('Verification accepted. At least 8 characters, with a letter and a number.');
}
window.addEventListener('hashchange', () => {
  const token = new URLSearchParams(location.hash.split('?')[1] || '').get('token');
  if (location.hash.startsWith('#reset?') && token) return openResetLink(token);
  if (!dashboardPage.hidden) openDashboardLocation();
});

// Emails, newest first. A reset link in the text becomes clickable.
function renderMail(messages) {
  const list = el('div', 'mail-list');
  if (!messages.length) list.append(el('p', 'muted', 'No email yet.'));
  for (const m of messages) {
    const card = el('article', m.unread ? 'mail-item unread' : 'mail-item');
    const head = el('div', 'mail-head');
    head.append(el('strong', null, m.subject), el('span', 'muted small', m.sent));
    const body = el('div', 'mail-body');
    for (const line of m.body.split('\n')) {
      if (line.startsWith('/#reset?token=')) {
        const a = el('a', null, `${location.origin}${line}`);
        a.href = line;
        body.append(a, document.createElement('br'));
      } else {
        body.append(line, document.createElement('br'));
      }
    }
    card.append(head, el('span', 'muted small', `From: Campus Connect · To: ${m.to}`), body);
    list.append(card);
  }
  return list;
}

// ---------- Welcome page ----------
function showWelcome() {
  clearStatReference();
  dashboardPage.hidden = true;
  loginPage.hidden = true;
  welcomePage.hidden = false;
  history.replaceState(null, '', location.pathname);
  window.scrollTo(0, 0);
  loadWelcome();
}

// Buttons and links with data-go open the welcome page or the sign-in form.
document.querySelectorAll('[data-go]').forEach((b) => b.addEventListener('click', (e) => {
  e.preventDefault();
  const go = b.dataset.go;
  if (go === 'welcome') return showWelcome();
  showLogin();
  history.replaceState(null, '', `#${go}`);
  window.scrollTo(0, 0);
}));

async function loadWelcome() {
  try {
    const res = await fetch('/api/welcome');
    if (!res.ok) return;
    const info = await res.json();
    updateEnvironmentPresentation(info.environment);
    if (info.current) document.getElementById('w-semester').textContent = `${info.current} semester`;
    const reg = document.getElementById('w-registration');
    const r = info.registration;
    if (r && info.next) {
      reg.textContent = Number(r.is_open)
        ? `Registration for ${info.next} is open until ${r.closes}`
        : `Registration for ${info.next} runs ${r.opens} – ${r.closes}`;
      reg.hidden = false;
    }
  } catch {
    // The welcome page still works without the semester and registration dates.
  }
  loadPublicSchedule();
}

// The public course explorer on the welcome page, with its semester and major filters.
let publicScheduleRequestId = 0;
async function loadPublicSchedule(params = {}) {
  const requestId = ++publicScheduleRequestId;
  const box = document.getElementById('w-schedule');
  // Keep the current filters usable, but clear courses from the previous selection immediately.
  const filters = box.querySelector('.filters');
  box.replaceChildren(...(filters ? [filters] : []), el('p', 'muted', 'Loading course options...'));
  box.setAttribute('aria-busy', 'true');
  try {
    const res = await fetch(`/api/major-browser?${new URLSearchParams(params)}`);
    if (requestId !== publicScheduleRequestId) return;
    if (!res.ok) throw new Error();
    const { blocks } = await res.json();
    if (requestId !== publicScheduleRequestId) return;
    box.replaceChildren(...blocks.map((b) => renderBlock(b, null, loadPublicSchedule)));
  } catch {
    if (requestId !== publicScheduleRequestId) return;
    box.replaceChildren(...(filters ? [filters] : []),
      el('p', 'muted', 'The schedule could not be loaded. Please try again later.'));
  } finally {
    if (requestId === publicScheduleRequestId) box.setAttribute('aria-busy', 'false');
  }
}

// On first load: signed in → dashboard; #login → the sign-in form; otherwise the welcome page.
fetch('/api/me').then((r) => (r.ok ? r.json() : null)).then((d) => {
  const token = new URLSearchParams(location.hash.split('?')[1] || '').get('token');
  if (location.hash.startsWith('#reset?') && token) return openResetLink(token);
  if (d) return showDashboard(d.user);
  const hash = location.hash.slice(1);
  const link = document.querySelector(`.w-cta [data-go="${hash}"]`);
  if (link) link.click();
  else showWelcome();
});
