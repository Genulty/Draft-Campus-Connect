// Presentation aliases only. Canonical API keys, record values and exported data are unchanged.
const irPresentationLabels = {
  'Current program memberships — legacy Students per major': 'Program Memberships',
  'Registered students by current primary-major department': 'Enrollment by Department',
  'Registered students by current primary major': 'Students by Major',
  'Current earned-credit standing': 'Academic Standing',
  'Recorded load classification': 'Enrollment Status',
  'Academic level': 'Academic Level',
  'Validated academic outcomes': 'Semester Academic Outcomes',
  'Grades by department — stored history (legacy)': 'Historical Grades by Department',
  'Historical Grades — All Semesters': 'Historical Grades — All Semesters',
  'Faculty and departmental offerings': 'Faculty & Departments',
  'Section enrollment and capacity': 'Course Registrations',
  'Enrollment Counts — Sections': 'Course Registrations',
  'Offered sections by department': 'Sections by Department',
  'Catalog majors': 'Degree Programs', 'Catalog minors': 'Minors', 'Catalog departments': 'Departments',
  'Full-time student profiles': 'Full-Time Student Profiles', 'Part-time student profiles': 'Part-Time Student Profiles',
  'Unknown load profiles': 'Enrollment Status Unavailable',
  'Distinct semester registrants': 'Registered Students', 'Course registrations': 'Course Registrations',
  'Low-enrollment sections (<5)': 'Sections with Fewer Than 5 Registrations',
  'Average registrations / section': 'Average Registrations per Section',
  'Manage internal report definition': 'Manage Report Details',
  'Internal publication': 'Report Availability', 'Report audit trail': 'Report Activity',
  'Recorded at (database clock)': 'Recorded At (Scenario Time)',
};
function irLabel(label) { return irPresentationLabels[label] || label; }
// Only Stat Department links are grouped; the other portals keep their original navigation.
function irSidebarGroups(links) {
  return [
    ['Analytics', ['stats', 'student-enrollment', 'course-analytics', 'academic-outcomes', 'ir-faculty', 'ir-reports']],
    ['Academic Reference', ['catalog', 'programs']],
    ['Account', ['inbox', 'account']],
  ].map(([label, ids], index) => {
    const group = el('div', 'ir-nav-group'); group.setAttribute('role', 'group');
    const heading = el('span', 'ir-nav-label', label); heading.id = 'ir-nav-group-' + index;
    group.setAttribute('aria-labelledby', heading.id); group.append(heading);
    group.append(...ids.map(id => links.find(link => link.dataset.view === id)).filter(Boolean));
    return group;
  });
}
function irCatalogNavigation(viewId) {
  const links = irQuickLinks({links:[{id:'catalog', label:'Course Catalog'}, {id:'prereq-search', label:'Prerequisite Search'}]});
  links.setAttribute('role', 'navigation'); links.setAttribute('aria-label', 'Course reference');
  links.querySelector('a[href="#' + viewId + '"]')?.setAttribute('aria-current', 'page');
  return links;
}
function irPageTitle(id, fallback) {
  return {stats:'Institutional Overview','student-enrollment':'Student Enrollment','course-analytics':'Course Analytics',
    'academic-outcomes':'Academic Outcomes','ir-progression':'Progression & Retention','ir-faculty':'Faculty & Departments',
    'ir-reports':'Institutional Reports','enrollment-counts':'Course Registrations',catalog:'Course Catalog',
    programs:'Degree Programs','prereq-search':'Prerequisite Search',inbox:'Inbox',account:'My Account'}[id] || fallback;
}
function irPageSubtitle(page, id) {
  if (id === 'ir-reports') return 'Generate and download university reports.';
  const semester = page.blocks?.find(b=>b.type==='filters')?.filters.find(f=>f.name==='semester');
  if (statAnalyticsViews.includes(id)) return semester?.options.find(o=>o[0]===semester.value)?.[1] || '';
  if (id === 'inbox') return 'Campus messages. External email delivery is not configured.';
  if (id === 'account') return 'Your campus ID and email cannot be changed.';
  if (id === 'prereq-search') return 'Find required prior courses and minimum grades.';
  return page.subtitle || '';
}
function irMethodologyNote(block) {
  const notes = {
    'Metric scope':'Profile counts describe current students. Registration measures follow the selected semester; neither is an official census.',
    'Grade-average definition':'Historical grade points summarize all recorded attempts, not cumulative student GPA. Posted outcomes apply the validation rules described above.',
    'Validated academic outcomes':'Recognized, posted course attempts must agree with course, term and registration records. F is an attempted failure; passing credit does not necessarily meet a program minimum. Repeated attempts remain visible, with earned credits awarded once per course.',
    'Course failure-rate comparison':'Failure rates summarize graded attempts. No approved high-failure threshold or instructor-performance classification is assumed.',
    'Grades by department — stored history (legacy)':'This all-time historical measure includes every department, including those without grades. Unsupported grade codes contribute zero points; validated outcomes exclude them.',
    'Withdrawals and exclusions':'Withdrawal rates are unavailable because withdrawal coding has not been established. Unposted or inconsistent attempts are excluded from completed-credit measures.',
    'Cumulative GPA and graduation':'Historical attempt averages are not cumulative student GPA. Graduation rates require verified degree awards and defined cohorts.',
    'Official retention and graduation unavailable':'Official retention and graduation reporting requires approved cohorts, census dates and verified degree awards.',
    'Excess demand unavailable':'Full sections do not establish unmet demand. Waitlist and reliable registration-attempt records are unavailable.',
  };
  if (block.endpoint === 'stat-save-report') return 'Report managers may edit report details and availability. Calculation methods and academic records cannot be edited here. Report publication does not approve academic policy.';
  if (block.type === 'ir-export') return 'CSV downloads contain the same permitted aggregate values and definitions as the report.';
  return notes[block.title] || block.note || (block.type==='ir-note' ? block.message : '');
}
function irPresentBlock(block) {
  if (block.type === 'message' && block.heading === 'Password recovery delivery unavailable') return {...block, message:'Password recovery delivery is unavailable. Contact your administrator.'};
  if (block.type !== 'form') return block;
  return {...block, title:irLabel(block.title), note:block.endpoint==='stat-save-report'?irMethodologyNote(block):block.note, submit:block.endpoint==='stat-save-report'?'Save Report Details':block.submit,
    fields:block.fields?.map(f=>({...f,label:irLabel(f.label),options:f.name==='publication_state'?f.options.map(([v,t])=>[v,v==='Published'?'Available to analysts':t]):f.options}))};
}

// Presentation only: consume released API values; do not recalculate eligibility or disclosure masks.
const irProtectedHelp = 'This value is hidden because the group is small or displaying it could reveal another protected count.';

function irDateLabel(value) {
  return new Intl.DateTimeFormat('en-US', {month:'short',day:'numeric',year:'numeric',timeZone:'UTC'}).format(new Date(value + 'T12:00:00Z'));
}
function irDisclosureHelp(root) {
  for (const cell of root.querySelectorAll('td,.ir-chart-value,.ir-kpi-value,.ir-metric-list dd')) {
    if (cell.textContent.trim() !== 'Withheld for privacy') continue;
    const label = el('abbr', 'ir-protected', 'Withheld for privacy');
    label.title = irProtectedHelp;
    label.tabIndex = 0;
    label.setAttribute('aria-label', 'Withheld for privacy. ' + irProtectedHelp);
    cell.replaceChildren(label);
  }
  return root;
}
function irDetails(title, nodes, open = false) {
  const d = el('details', 'ir-disclosure'); d.open = open;
  const summary = el('summary', null, title), body = el('div', 'ir-disclosure-body');
  body.append(...nodes); d.append(summary, body); return d;
}
function irSection(title, nodes, description = '') {
  const section = el('section', 'ir-section');
  const heading = el('div', 'ir-section-heading'); heading.append(el('h2', null, title));
  if (description) heading.append(el('p', 'muted small', description));
  section.append(heading, ...nodes); return section;
}
function irMetricList(items) {
  const list = el('dl', 'ir-metric-list');
  for (const item of items) { const pair = el('div'); pair.append(el('dt', null, irLabel(item.label)), el('dd', null, String(item.value))); list.append(pair); }
  return irDisclosureHelp(list);
}
function irKpis(items, primary = false) {
  const grid = el('div', 'ir-kpis' + (primary ? ' ir-primary-kpis' : ''));
  for (const item of items) {
    const card = el('section', 'ir-kpi'); card.dataset.metric = item.source || item.label;
    card.append(el('h3', null, irLabel(item.label)), el('strong', 'ir-kpi-value', String(item.value)));
    if (item.detail) card.append(el('p', 'muted small', item.detail));
    grid.append(card);
  }
  return irDisclosureHelp(grid);
}
function irTable(block, viewId, title = block.title) {
  const historical = block.title.startsWith('Grades by department');
  if (historical && title === block.title) title = 'Historical Grades by Department — All Semesters';
  title = irLabel(title);
  const rows = block.title === 'Report audit trail' ? block.rows.map(row => [
    ({enrollment:'Student Enrollment',courses:'Course Analytics',outcomes:'Academic Outcomes',progression:'Progression & Retention',faculty:'Faculty & Departments'})[row[0]] || row[0],
    ({Generate:'Viewed',Export:'Exported',DefinitionUpdate:'Updated details',Publish:'Published'})[row[1]] || row[1], ...row.slice(2)]) : block.rows;
  const table = renderBlock({ ...block, rows, title, columns:block.columns.map(irLabel), note: '' }, viewId);
  if (historical) table.querySelector('.table-head')?.after(el('p', 'muted small note', 'All semesters and departments · historical attempts, not cumulative student GPA.'));
  if (viewId === 'student-enrollment' && title === 'Program Memberships') table.querySelector('.table-head')?.after(el('p', 'muted small note', 'Current students associated with each degree program, regardless of semester registration.'));
  table.classList.add('ir-report-table'); table.dataset.sourceTitle = block.title;
  for (const row of table.querySelectorAll('tbody tr')) for (const [index, cell] of [...row.cells].entries()) if (['Title','Major','Department','Program','Prerequisites','Prerequisite title'].includes(block.columns[index])) cell.dataset.irWrap = 'true';
  const scroll = table.querySelector('.table-wrap');
  if (scroll) { scroll.tabIndex = 0; scroll.setAttribute('role', 'region'); scroll.setAttribute('aria-label', title + ' — scroll for all rows and columns'); }
  return irDisclosureHelp(table);
}
function irProgramsTable(block, viewId) {
  // Sort released values only; never infer a rank for a withheld count.
  const ordered = [...block.series].sort((a, b) => {
    if (typeof a.value === 'number' && typeof b.value === 'number') return b.value - a.value || a.label.localeCompare(b.label, 'en');
    if (typeof a.value === 'number') return -1;
    if (typeof b.value === 'number') return 1;
    return a.label.localeCompare(b.label, 'en');
  });
  const card = irTable({ type: 'table', title: 'Students by Major', columns: ['Major', 'Students'], rows: ordered.map(r => [r.label, r.value]), sortable: true }, viewId);
  card.classList.add('ir-programs-table'); card.dataset.sourceTitle = block.title;
  const table = card.querySelector('table'); table.id = 'ir-programs-table';
  table.tHead.rows[0].cells[1].setAttribute('aria-sort', 'descending');
  const toggle = el('button', 'ir-text-button', 'View all programs');
  toggle.type = 'button'; toggle.setAttribute('aria-controls', table.id);
  let expanded = false;
  const refresh = () => {
    const rows = [...table.tBodies[0].rows];
    rows.forEach((row, index) => { row.hidden = !expanded && index >= 6; });
    toggle.textContent = expanded ? 'Show fewer' : 'View all programs';
    toggle.setAttribute('aria-expanded', String(expanded));
    const count = card.querySelector('.table-head .muted');
    if (count) count.textContent = expanded ? `${rows.length} programs` : `${Math.min(6, rows.length)} of ${rows.length} programs`;
  };
  // The existing sorter runs first; derive both views from that same DOM order.
  for (const button of table.querySelectorAll('thead button')) button.addEventListener('click', refresh);
  toggle.addEventListener('click', () => { expanded = !expanded; refresh(); });
  const caption = block.caption || 'Selected-semester registrants by current primary major. All programs include zeros and values withheld for privacy.';
  card.querySelector('.table-head').after(el('p', 'muted small ir-programs-caption', caption));
  card.append(toggle); refresh(); return card;
}
function irCompactChart(block, viewId, overview = false) {
  if (overview) return irProgramsTable(block, viewId);
  const card = el('section', 'table-card ir-comparison'); card.dataset.sourceTitle = block.title;
  card.append(el('h3', null, overview ? 'Students by Major' : irLabel(block.title)));
  // Rank only already-released numbers. Protected values are never inferred or plotted.
  const series = block.preserveOrder ? [...block.series] : [...block.series].sort((a, b) => typeof a.value === 'number' && typeof b.value === 'number' ? b.value - a.value : typeof a.value === 'number' ? -1 : typeof b.value === 'number' ? 1 : 0);
  const mount = el('div'), toggle = el('button', 'ir-text-button', overview ? 'View all programs' : 'View all');
  toggle.type = 'button'; toggle.setAttribute('aria-expanded', 'false');
  let expanded = false;
  const draw = () => {
    const chart = renderIRBlock({ ...block, title: '', series: expanded ? series : series.slice(0, 6) });
    chart.querySelector('h3')?.remove(); chart.querySelector('p')?.remove();
    mount.replaceChildren(irDisclosureHelp(chart));
    toggle.textContent = expanded ? 'Show fewer' : overview ? 'View all programs' : 'View all';
    toggle.setAttribute('aria-expanded', String(expanded));
  };
  toggle.addEventListener('click', () => { expanded = !expanded; draw(); });
  const caption = block.caption ?? '';
  if (caption) card.append(el('p', 'muted small', caption));
  card.append(mount);
  if (series.length > 6 || overview) card.append(toggle);
  draw(); return card;
}
function irQuickLinks(block, semester) {
  const links = el('div', 'ir-quick-links');
  for (const target of block.links) {
    const link = el('a', null, target.id==='enrollment-counts'?'Course Registrations — section details':target.id==='ir-progression'?'Enrollment Continuation — compare semesters':target.label);
    const analytics = statAnalyticsViews.includes(target.id);
    link.href = '#' + target.id + (semester && analytics ? '?' + new URLSearchParams({semester}) : '');
    links.append(link);
  }
  return links;
}
function irExportAction(block) {
  const card = el('section', 'ir-export-toolbar');
  const description = el('div'); description.append(el('strong', null, 'Export report'), el('p', 'muted small', 'Download aggregate results and reporting definitions.'));
  card.append(description);
  if (block.enabled) { const link = el('a', 'row-action', 'Download aggregate CSV'); link.href = block.href; card.append(link); }
  else card.append(el('p', 'small', 'CSV unavailable until internal publication and disclosure configuration.'));
  return card;
}
// Consume the existing server-provided filter choices and authorized export URL.
function irReportSelection(page, blocks) {
  const filters = blocks.find(block => block.type === 'filters')?.filters || [];
  const selection = el('section', 'ir-report-selection');
  const heading = el('h2', null, 'Selected Report'); heading.id = 'ir-selected-report-title';
  selection.setAttribute('aria-labelledby', heading.id); selection.append(heading);
  const list = el('dl', 'ir-report-filters');
  for (const filter of filters) {
    const pair = el('div');
    const label = filter.name === 'report' ? 'Report Type' : filter.label;
    const value = filter.options.find(option => option[0] === filter.value)?.[1] || 'Unavailable';
    pair.append(el('dt', null, label), el('dd', null, value)); list.append(pair);
  }
  selection.append(list);
  const report = filters.find(filter => filter.name === 'report')?.value;
  const primary = blocks.find(block => block.type === 'table' && (report === 'courses' ? block.columns.includes('CRN') : block.title === 'Validated academic outcomes'));
  let emptyMessage = '';
  if (report === 'courses' && primary && !primary.rows.length) emptyMessage = 'No sections match these filters.';
  if (report === 'outcomes' && primary && primary.rows.every(row => row[1] === 0)) emptyMessage = 'No posted grades for this semester. Available all-time history remains included in the CSV.';
  if (emptyMessage) { const note = el('p', 'muted small', emptyMessage); note.setAttribute('role', 'status'); selection.append(note); }
  const action = blocks.find(block => block.type === 'ir-export');
  if (action?.enabled) {
    const download = el('a', 'row-action ir-report-download', 'Download Report (CSV)');
    download.href = action.href; selection.append(download);
  } else {
    const download = el('button', 'row-action ir-report-download', 'Download Report (CSV)');
    download.type = 'button'; download.disabled = true; selection.append(download);
    const reason = page.report_definition?.publication !== 'Published' ? 'This report is not published for download.' : 'Download unavailable. Reporting permissions and privacy configuration are required.';
    const note = el('p', 'muted small', reason); note.setAttribute('role', 'status'); selection.append(note);
  }
  return selection;
}
function irDefinitions(page, viewId, blocks) {
  const synthetic = page.disclosure_policy?.synthetic_verified ?? portalEnvironmentState.synthetic_verified;
  const reportingDates = page.reporting_dates || (portalEnvironmentState.demo ? {...portalEnvironmentState, demo:true} : null);
  // One reusable reference for the Stat portal, rather than a glossary section on every page.
  let reference = document.getElementById('ir-reporting-definitions');
  if (!reference) {
    reference = el('dialog', 'ir-definitions-dialog'); reference.id = 'ir-reporting-definitions';
    reference.setAttribute('aria-labelledby', 'ir-definitions-title');
    const heading = el('header', 'ir-definitions-heading');
    const title = el('h2', null, 'Reporting Definitions & Methodology'); title.id = 'ir-definitions-title';
    const close = el('button', 'secondary', 'Close'); close.type = 'button'; close.dataset.closeDefinitions = '';
    close.setAttribute('aria-label', 'Close reporting definitions');
    close.addEventListener('click', () => reference.close());
    reference.addEventListener('keydown', event => {
      if (event.key !== 'Tab') return;
      const controls = [...reference.querySelectorAll('button,a[href],summary,input,select,textarea,[tabindex]')]
        .filter(node => !node.matches(':disabled,[tabindex="-1"]') && node.getClientRects().length);
      const first = controls[0], last = controls.at(-1);
      if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
      else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    });
    heading.append(title, close); reference.append(heading, el('div', 'ir-definitions-body'));
    reference.addEventListener('close', () => {
      if (reference.irOpener?.isConnected && !document.getElementById('dashboard-page').hidden && document.getElementById('dashboard-page').dataset.role === 'StatDept') { reference.irOpener.setAttribute('aria-expanded', 'false'); reference.irOpener.focus(); }
    });
    document.getElementById('dashboard-page').append(reference);
  }
  const glossary = [
    ['About this environment', synthetic ? 'This environment contains fictional people and academic records for demonstration. It is not the university production system. No demonstration result is an official university statistic.' : (portalEnvironmentState.demo || page.reporting_dates?.demo ? 'This is a demonstration environment. Reporting dates and data availability are described below; no official census or institutional outcome is implied.' : 'Reporting dates and data availability are described below. These observations are not an official census or verified institutional outcome.')],
    ['Student profiles', 'Current student accounts, regardless of semester registration. Not a historical census.'],
    ['Semester registrants', 'Distinct students with at least one registration in the selected semester, grouped using their current profile attributes.'],
    ['Course registrations', 'One student–section registration is one occupied seat. Linked labs do not add a second registration or award duplicate credits.'],
    ['Students by Major', 'Selected-semester registrants grouped by current primary major; each student is counted once. All 16 programs remain available, including zeros.'],
    ['Program memberships', 'Current program declarations, regardless of semester registration. Students with multiple declared majors may count in more than one program; memberships are not additive student headcounts.'],
    ['Department enrollment', 'Selected-semester students grouped by their current primary-major department. Secondary-major memberships are excluded from this headcount.'],
    ['Recorded enrollment status', 'Full-time/part-time is the recorded student classification, not a status inferred from the current number of registered credits.'],
    ['Earned-credit standing', 'Undergraduate standing uses validated posted earned credits, once per eligible course. Failed, unsupported, future or conflicting attempts and in-progress enrollment do not earn credits. Graduate standing is not derived from undergraduate thresholds. Historical classification snapshots are unavailable.'],
    ['Seat utilization', 'Occupied seats divided by offered section capacity for the selected semester and filters. Registrations count seats, not distinct students or unmet demand.'],
    ['Historical grade points', 'The original all-time mean across stored historical attempts is unweighted and independent of semester filters. It is not average student cumulative GPA. The historical calculation assigns zero points to unsupported grade codes; validated semester outcomes exclude unsupported evidence and are reported separately.'],
    ['Validated academic outcomes', 'Recognized, reconciled posted attempts only. Repeats remain attempts; a distinct course awards earned credit once, in its earliest valid passing term. Passing credit does not establish a program minimum or graduation eligibility.'],
    ['Enrollment continuation', 'Observed registration in consecutive catalog terms is not an official retention rate. Selected-term-only students are not necessarily new entrants.'],
    ['Faculty and departments', 'Faculty classifications are current records. Department membership counts can include a faculty member more than once across departments. Departments with offerings are not an official active/inactive designation.'],
    ['Unavailable measures', 'Official retention, graduation, withdrawal and excess-demand measures require authoritative cohorts, census dates, degree awards or demand records. Missing definitions or records are not replaced with estimated outcomes.'],
  ];
  if (portalEnvironmentState.demo) glossary.push(['About Campus Connect', 'Academic demonstration by Julio Larrea, Muiz M. Onifade and Pavel Clarke. Harvest Hill University is the fictional institutional setting.']);
  if (!synthetic) glossary.push(['Withheld for privacy', irProtectedHelp]);
  const body = reference.querySelector('.ir-definitions-body');
  body.replaceChildren(irMetricList(glossary.map(([label, value]) => ({ label, value }))));
  if (reportingDates) {
    const dates = reportingDates;
    body.append(el('p', 'muted small', `Report generated: ${dates.generated_at}. Reporting as of: ${irDateLabel(dates.evaluation_date)}${dates.demo ? ' (scenario date, not today or an official census date)' : ''}. The selected semester defines the reporting scope; it does not establish a historical census.`));
  }
  // Keep report-specific evidence/methodology, without repeating definitions covered above.
  const covered = new Set(['Academic level', 'Recorded load classification', 'Current earned-credit standing',
    'Registered students by current primary major', 'Current program memberships — legacy Students per major',
    'Registered students by current primary-major department', 'Section enrollment and capacity', 'Enrollment Counts — Sections',
    'Faculty and departmental offerings']);
  const seen = new Set(), notes = [];
  for (const block of blocks) {
    const note = irMethodologyNote(block);
    if (!note || seen.has(note) || covered.has(block.title) || block.title?.startsWith('Observed registration continuation:')) continue;
    if (synthetic && ['Reporting scope', 'Proposed disclosure policy', 'Metric scope', 'Grade-average definition'].includes(block.title)) continue;
    seen.add(note); const item = el('section', 'ir-method-item');
    item.append(el('h3', null, irLabel(block.title) || 'Report information'), el('p', null, note)); notes.push(item);
  }
  if (notes.length) body.append(irDetails('About this report — ' + irPageTitle(viewId,page.title), notes));
  if (viewId === 'ir-reports') {
    const management = blocks.find(block => block.endpoint === 'stat-save-report');
    if (management) {
      const nodes = [renderBlock(irPresentBlock(management), viewId)];
      const trail = blocks.find(block => block.title === 'Report audit trail');
      if (trail) nodes.push(irDetails('Recent report activity', [irTable(trail, viewId)]));
      body.append(irDetails('Report management', nodes));
    }
  }
  return reference;
}
function irDefinitionsLink(reference) {
  const help = el('button', 'ir-text-button', 'Reporting definitions'); help.type = 'button';
  help.setAttribute('aria-controls', reference.id); help.setAttribute('aria-haspopup', 'dialog'); help.setAttribute('aria-expanded', 'false');
  help.addEventListener('click', () => {
    reference.irOpener = help; reference.showModal(); reference.scrollTop = 0; help.setAttribute('aria-expanded', 'true');
    reference.querySelector('[data-close-definitions]').focus();
  });
  return help;
}
function renderStatPage(page, viewId) {
  const blocks = page.blocks || [], tables = blocks.filter(b => b.type === 'table'), charts = blocks.filter(b => b.type === 'ir-chart');
  const find = title => tables.find(b => b.title === title);
  const itemList = blocks.filter(b => b.type === 'stats').flatMap(b => b.items);
  const item = label => itemList.find(i => i.label === label);
  const semesterFilter = blocks.find(b => b.type === 'filters')?.filters.find(f => f.name === 'semester');
  const selectedSemester = semesterFilter?.value;
  const selectedSemesterLabel = semesterFilter?.options.find(o => o[0] === selectedSemester)?.[1] || 'the selected semester';
  const render = source => { const b=irPresentBlock(source); return b.type === 'ir-links' ? irQuickLinks(b, selectedSemester) : b.type === 'ir-export' ? irExportAction(b) : b.type === 'table' ? irTable(b, viewId) : b.type === 'ir-chart' ? irCompactChart(b, viewId) : b.type === 'stats' ? irKpis(b.items) : renderBlock(b, viewId); };
  const definitions = irDefinitions(page, viewId, blocks), output = [];
  const analytics = ['stats', 'student-enrollment', 'course-analytics', 'enrollment-counts', 'academic-outcomes', 'ir-progression', 'ir-faculty', 'ir-reports'].includes(viewId);
  if (analytics) {
    const context = el('div', 'ir-context');
    const dates = page.reporting_dates;
    const synthetic = page.disclosure_policy?.synthetic_verified === true;
    // A single server-controlled Demo environment badge is in the global header.
    const proposed = page.disclosure_policy?.proposed ?? true;
    if (!synthetic) context.append(el('span', 'ir-badge is-provisional', page.disclosure_policy?.configured === false ? 'Privacy policy unavailable' : proposed ? 'Proposed privacy policy' : 'Disclosure controls enabled'));

    const help = irDefinitionsLink(definitions);
    context.append(help); if (page.report_definition && viewId !== 'ir-reports') context.append(el('span', 'ir-badge', page.report_definition.publication === 'Published' ? 'Available to analysts' : 'Draft report')); output.push(context);
  }
  if (['catalog', 'prereq-search'].includes(viewId)) output.push(irCatalogNavigation(viewId));
  output.push(...blocks.filter(b => b.type === 'filters').map(block => {
    if (viewId !== 'ir-reports') return render(block);
    const filters = block.filters.map(filter => filter.name === 'report' ? {
      ...filter, label:'Report Type', options:filter.options.filter(([value]) => value !== 'progression'),
    } : filter);
    const bar = render({...block, filters});
    for (const [index, select] of [...bar.querySelectorAll('select')].entries()) select.setAttribute('aria-label', filters[index].label);
    return bar;
  }));
  if (viewId === 'ir-reports') {
    output.push(irReportSelection(page, blocks));
    return output;
  }
  const scoped = text => el('p', 'ir-qualification', text);
  if (viewId === 'stats') {
    const sum = (...labels) => { const values = labels.map(label => item(label)?.value); return values.every(v => typeof v === 'number') ? values.reduce((a, b) => a + b, 0) : 'Withheld for privacy'; };
    const metric = (label, source, detail) => ({ label, source, value: item(source)?.value ?? 'Unavailable', detail });
    const sections = itemList.find(i => i.label.endsWith(' sections'));
    const primary = [
      { label: 'Student profiles', value: sum('Undergraduate students', 'Graduate students'), detail: 'Current student profiles' },
      metric('Registered students', 'Distinct registered students', 'Students registered this semester'),
      metric('Registered undergraduates', 'Registered undergraduates', 'Registered this semester'),
      metric('Registered graduates', 'Registered graduates', 'Registered this semester'),
      { label: 'Faculty', value: sum('Full-time faculty', 'Part-time faculty'), detail: 'Current full-/part-time faculty' },
      { label: 'Course sections', source: sections?.label, value: sections?.value ?? 'Unavailable', detail: 'Selected semester' },
      metric('Seat utilization', 'Seat utilization', 'Registrations ÷ offered seats'),
      metric('Historical grade points', 'Overall grade average (all departments)', 'All-time attempt mean · not GPA'),
    ];
    output.push(irKpis(primary, true));
    if (item('Distinct registered students')?.value === 0) { const empty = scoped('No registrations recorded for ' + selectedSemesterLabel + '.'); empty.setAttribute('role', 'status'); output.push(empty); }
    const used = new Set(primary.map(i => i.source).filter(Boolean));
    output.push(irDetails('Additional institutional metrics', [irMetricList(itemList.filter(i => !used.has(i.label)))]));
    const chart = charts.find(b => b.title === 'Primary-major enrollment comparison');
    if (chart) output.push(irCompactChart({ ...chart, caption: 'Selected-semester registrants by current primary major. View all programs includes every degree program, including zero counts.' }, viewId, true));
    output.push(...blocks.filter(b => b.type === 'ir-links').map(render));
  } else if (viewId === 'student-enrollment') {
    output.push(irSection('Enrollment Summary', [irKpis(itemList)], 'Selected semester · people and course registrations are separate measures.'));
    output.push(...blocks.filter(b => b.type === 'ir-links').map(render));
    const classification = el('div', 'ir-comparison-grid');
    for (const title of ['Academic level', 'Recorded load classification']) if (find(title)) classification.append(render(find(title)));
    output.push(irSection('Student Classification', [classification], 'Current level and enrollment status of registered students.'));
    if (find('Current earned-credit standing')) output.push(irSection('Academic Standing', [irTable(find('Current earned-credit standing'), viewId, 'Standing Distribution')], 'Current standing from posted earned credits; excludes enrolled credits.'));
    const chart = charts.find(b => b.title === 'Primary-major enrollment comparison');
    if (chart) output.push(irProgramsTable({ ...chart, caption: 'Selected-semester registrants by current primary major. View all programs includes every degree program, including zero counts.' }, viewId));
    const unassigned = blocks.find(b => b.title === 'Unassigned primary program'); if (unassigned) output.push(scoped(unassigned.message));
    const detailed = tables.filter(b => !['Academic level', 'Recorded load classification', 'Current earned-credit standing', 'Registered students by current primary major'].includes(b.title));
    output.push(irDetails('Detailed Enrollment Tables', detailed.map(b => irTable(b, viewId, b.title === 'Current program memberships — legacy Students per major' ? 'Program Memberships' : b.title))));
  } else if (viewId === 'course-analytics' || viewId === 'enrollment-counts') {
    output.push(irKpis(itemList.filter(i => ['Sections', 'Occupied seats', 'Available seats', 'Seat utilization'].includes(i.label)), true));
    output.push(irDetails('Capacity details', [irMetricList(itemList.filter(i => !['Sections', 'Occupied seats', 'Available seats', 'Seat utilization'].includes(i.label)))]));
    const sectionTable = tables.find(b => b.columns.includes('CRN')); if (sectionTable) { if (!sectionTable.rows.length) output.push(scoped('No sections match these filters. Clear the department/course filters or choose another semester.')); output.push(render(sectionTable)); }
    output.push(scoped('Registrations measure occupied seats, not unmet demand.'));
    if (charts[0]) output.push(render(charts[0]));
    const rest = tables.filter(b => b !== sectionTable && b.title !== 'Report audit trail');
    if (rest.length) output.push(irDetails('Department detail', rest.map(render)));
  } else if (viewId === 'academic-outcomes') {
    output.push(scoped('Results reflect posted course grades for the selected semester, not cumulative student GPA.'));
    const full = find('Validated academic outcomes');
    if (full) {
      const empty = full.rows.every(row => row[1] === 0);
      if (empty) {
        const message = scoped('No posted grades are available for this selection. Historical results remain available below.');
        message.setAttribute('role', 'status'); output.push(message);
      }
      const summaryColumns = [0, 1, 2, 8, 10, 11];
      const summary = {...full, title:'Academic Outcomes Summary',
        columns:summaryColumns.map(index => full.columns[index]),
        rows:full.rows.map(row => summaryColumns.map(index => row[index]))};
      output.push(empty ? irDetails('Academic Outcomes Summary', [render(summary)]) : render(summary));
      // Department identifies each distribution; the summary already contains the other totals/rates.
      const detailColumns = [0, 3, 4, 5, 6, 7, 9];
      const detail = {...full, title:'Department Grade Distribution',
        columns:detailColumns.map(index => full.columns[index]),
        rows:full.rows.map(row => detailColumns.map(index => row[index]))};
      output.push(irDetails('Grade Distribution & Credit Details', [render(detail)]));
    } else {
      const message = scoped('Semester outcomes are unavailable. Historical results remain available below.');
      message.setAttribute('role', 'status'); output.push(message);
    }
    // The failure-count chart repeats the distribution's F column. Its API/report/export remain intact.
    const courseTables = tables.filter(block => block !== full && !block.title.startsWith('Grades by department'));
    if (courseTables.length) output.push(irDetails('Course Outcomes & Comparisons', courseTables.map(render)));
    const history = tables.find(block => block.title.startsWith('Grades by department'));
    if (history) output.push(irDetails('All-Time Grade History', [irTable(history, viewId, 'Historical Grades — All Semesters')]));
  } else if (viewId === 'ir-progression') {
    output.push(irQuickLinks({links:[{id:'student-enrollment', label:'Back to Student Enrollment'}]}, selectedSemester));
    const continuation = tables.find(b => b.title.startsWith('Observed registration'));
    const continuationContent = [];
    if (continuation) {
      const labels = ['Registered in both terms', 'Previous term only', 'Selected term only'];
      continuationContent.push(irKpis(continuation.rows.map((r, i) => ({ label: labels[i] || r[0], source: r[0], value: r[1] }))));
      continuationContent.push(irDetails('View enrollment comparison table', [irTable(continuation, viewId, 'Semester registration comparison')]));
    } else continuationContent.push(scoped('No earlier semester is available for comparison.'));
    continuationContent.push(scoped('Observed registrations, not an official retention rate.'));
    output.push(irSection('Enrollment Continuation', continuationContent, continuation ? continuation.title.replace('Observed registration continuation: ', '') : 'Select a semester with an earlier recorded term.'));
    // Academic Standing remains in Student Enrollment; avoid a second copy here.
    output.push(irSection('Graduation & Retention Reporting', [
      irMetricList([{ label: 'Official retention reporting', value: 'Definition pending' }, { label: 'Graduation reporting', value: 'Data unavailable' }]),
      scoped('Approved cohorts and verified degree awards are required; official rates are unavailable.'),
    ]));
  } else if (viewId === 'ir-faculty') {
    output.push(scoped('Current departmental affiliations; a faculty member can belong to multiple departments.'));
    output.push(...tables.map(render));
    if (charts.length) output.push(irDetails('Department comparisons', charts.map(render)));
  } else if (viewId === 'catalog' || viewId === 'programs') {
    const primary = viewId === 'catalog' ? tables.find(b => b.title === 'Courses in this department') : tables.find(b => b.title.startsWith('Course requirements:'));
    if (primary) output.push(render(primary));
    output.push(...tables.filter(b => b !== primary).map(b => irDetails(b.title, [render(b)])));
    output.push(...blocks.filter(b => !['table', 'filters'].includes(b.type)).map(render));
  } else {
    output.push(...blocks.filter(b => !['filters', 'ir-note', 'ir-export'].includes(b.type) && b.title !== 'Report audit trail').map(b => viewId === 'account' && b.type === 'stats' ? irMetricList(b.items) : render(b)));
    if (viewId === 'inbox' && !blocks.some(b => b.type === 'mail' && b.messages?.length)) output.at(-1)?.classList.add('ir-empty');
  }
  if (!analytics) output.push(irDefinitionsLink(definitions));
  return output;
}
