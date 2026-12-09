// Admin sidebar categories (UI only): every Admin link is still present with its route, opens its page for Read-Only
// and Read-Write admins, categories collapse by default except the active page's, open on direct links, chevrons and
// aria-expanded follow the state, keyboard works, the sidebar stays in the viewport with its own scrolling, small
// screens keep every link reachable, and the Student, Faculty and Stat sidebars are unchanged. Read-only.
// Usage: DEMO_PASSWORD=<public seed password> SIDEBAR_BASE=http://127.0.0.1:PORT node tests/admin-sidebar-navigation.cjs
const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const base = process.env.SIDEBAR_BASE || '';
assert.match(base, /^http:\/\/(127\.0\.0\.1|localhost):\d+$/, 'SIDEBAR_BASE must be a loopback server');
let checks = 0;
const eq = (a, b, m) => { assert.deepEqual(a, b, m); checks++; };
const expected = [
  ['', ['admin-overview']],
  ['User Management', ['create-user', 'reset-password', 'update-user-info', 'recovery-emails']],
  ['Student Management', ['student-records', 'admin-register', 'holds', 'program-requests']],
  ['Course Management', ['create-course', 'edit-course', 'catalog', 'prereq-search']],
  ['Section Management', ['create-section', 'edit-section', 'cancel-sections', 'master-schedule']],
  ['Departments & Programs', ['manage-departments', 'manage-programs', 'programs', 'faculty-departments']],
  ['Faculty Management', ['faculty-roster']],
  ['Facilities', ['buildings-rooms', 'room-availability']],
  ['System Administration', ['audit']],
  ['', ['inbox', 'account']],
];
const titleCase = text => text.split(' ').every(w => /^(a|&)$/.test(w) || /^[A-Z]/.test(w));

(async () => {
  const browser = await chromium.launch();
  for (const [id, level] of [[300001, 'Read-Write'], [300003, 'Read-Only']]) {
    const context = await browser.newContext({ viewport: { width: 1280, height: 720 } });
    const page = await context.newPage();
    const errors = []; page.on('pageerror', e => errors.push(String(e)));
    eq((await page.request.post(base + '/api/login', { data: { email: String(id), role: 'Admin', password: process.env.DEMO_PASSWORD } })).status(), 200, `${level} signs in`);
    const serverViews = (await (await page.request.get(base + '/api/views')).json()).views.map(v => v.id);
    await page.goto(base + '/#admin-overview'); await page.reload();
    await page.locator('#nav a[data-view="admin-overview"].active').waitFor();

    // Every server-provided Admin view is in the sidebar exactly once, with its original hash, in the agreed order.
    const navIds = await page.locator('#nav a[data-view]').evaluateAll(as => as.map(a => [a.dataset.view, a.getAttribute('href')]));
    eq(navIds.map(([v]) => v).sort(), [...serverViews].sort(), `${level}: every Admin link kept, none added`);
    eq(navIds.every(([v, href]) => href === `#${v}`), true, `${level}: routes and hashes unchanged`);
    eq(navIds.map(([v]) => v), expected.flatMap(([, ids]) => ids), `${level}: categories and order`);
    const groups = await page.locator('.admin-nav-group').evaluateAll(gs => gs.map(g => [g.querySelector('.admin-nav-toggle .admin-nav-text').textContent,
      [...g.querySelectorAll('a[data-view]')].map(a => a.dataset.view), g.querySelector('.admin-nav-toggle').getAttribute('aria-expanded'),
      !!g.querySelector('.admin-nav-icon'), !!g.querySelector('.admin-nav-chevron')]));
    eq(groups.map(([l, ids]) => [l, ids]), expected.filter(([l]) => l).map(([l, ids]) => [l, ids]), `${level}: category names and members`);
    eq(groups.every(([, , , icon, chevron]) => icon && chevron), true, `${level}: every category has an icon and a chevron`);
    eq(groups.map(([, , open]) => open), groups.map(() => 'false'), `${level}: categories collapsed on Overview`);
    const labels = await page.locator('#nav a[data-view] .admin-nav-text, .admin-nav-toggle .admin-nav-text').allTextContents();
    eq(labels.filter(t => !titleCase(t)), [], `${level}: Title Case labels`);
    eq(await page.locator('.admin-nav-items a:visible').count(), 0, `${level}: collapsed links hidden (and out of the tab order)`);

    // Every link opens its page; only its category is opened automatically; the white active highlight is kept.
    for (const [label, ids] of expected) for (const view of ids) {
      if (label) {
        const toggle = page.locator('.admin-nav-toggle', { hasText: label });
        if ((await toggle.getAttribute('aria-expanded')) !== 'true') await toggle.click();
      }
      const response = page.waitForResponse(r => r.url().includes(`/api/views/${view}`));
      await page.locator(`#nav a[data-view="${view}"]`).click();
      eq((await response).status(), 200, `${level} ${view}: page loads`);
      await page.locator(`#nav a[data-view="${view}"].active[aria-current="page"]`).waitFor();
      eq(new URL(page.url()).hash.split('?')[0], `#${view}`, `${level} ${view}: URL hash`);
      const bg = await page.locator(`#nav a[data-view="${view}"]`).evaluate(a => getComputedStyle(a).backgroundColor);
      eq(bg, 'rgb(255, 255, 255)', `${level} ${view}: white active highlight`);
    }

    // Direct navigation (new load) opens only the active page's category; others start collapsed.
    for (const [label, ids] of expected.filter(([l]) => l)) {
      await page.goto(base + `/#${ids[ids.length - 1]}`); await page.reload();
      await page.locator(`#nav a[data-view="${ids[ids.length - 1]}"].active`).waitFor();
      const open = await page.locator('.admin-nav-toggle[aria-expanded="true"] .admin-nav-text').allTextContents();
      eq(open, [label], `${level}: direct #${ids[ids.length - 1]} opens only ${label}`);
      eq(await page.locator(`#nav a[data-view="${ids[ids.length - 1]}"]`).isVisible(), true, `${level}: active link visible`);
    }
    // Back/Forward re-opens the category of the page shown.
    await page.goto(base + '/#holds'); await page.reload(); await page.locator('#nav a[data-view="holds"].active').waitFor();
    await page.locator('.admin-nav-toggle', { hasText: 'Facilities' }).click();
    await page.locator('#nav a[data-view="room-availability"]').click(); await page.locator('#nav a[data-view="room-availability"].active').waitFor();
    await page.locator('.admin-nav-toggle', { hasText: 'Student Management' }).click();   // user collapses it
    await page.goBack(); await page.locator('#nav a[data-view="holds"].active').waitFor();
    eq(await page.locator('.admin-nav-toggle', { hasText: 'Student Management' }).getAttribute('aria-expanded'), 'true', `${level}: Back re-opens the page's category`);

    // Keyboard: Tab reaches the toggles, Enter/Space toggles, expanded links are focusable and open with Enter.
    await page.goto(base + '/#admin-overview'); await page.reload(); await page.locator('#nav a[data-view="admin-overview"].active').waitFor();
    const toggle = page.locator('.admin-nav-toggle', { hasText: 'Course Management' });
    await toggle.focus(); await page.keyboard.press('Enter');
    eq(await toggle.getAttribute('aria-expanded'), 'true', `${level}: Enter expands`);
    await page.keyboard.press('Tab');
    eq(await page.evaluate(() => document.activeElement.dataset.view), 'create-course', `${level}: Tab moves into the category`);
    await page.keyboard.press('Enter'); await page.locator('#nav a[data-view="create-course"].active').waitFor();
    await toggle.focus(); await page.keyboard.press('Space');
    eq(await toggle.getAttribute('aria-expanded'), 'false', `${level}: Space collapses`);
    eq(await page.locator('.admin-nav-toggle', { hasText: 'Course Management' }).getAttribute('aria-controls'),
      await page.locator('.admin-nav-items', { has: page.locator('a[data-view="create-course"]') }).getAttribute('id'), `${level}: aria-controls`);

    // Fixed sidebar: branding at the top, account and Sign out visible at the bottom, navigation scrolls on its own.
    await page.goto(base + '/#audit'); await page.reload(); await page.locator('#nav a[data-view="audit"].active').waitFor();
    for (const t of await page.locator('.admin-nav-toggle').all()) if ((await t.getAttribute('aria-expanded')) !== 'true') await t.click();
    await page.mouse.wheel(0, 4000); await page.waitForTimeout(200);
    const box = await page.evaluate(() => {
      const r = s => document.querySelector(s).getBoundingClientRect();
      const nav = document.querySelector('#nav');
      return { brand: r('.sidebar .brand').top, logout: r('#logout').bottom, sidebar: r('.sidebar').top, scrollable: nav.scrollHeight > nav.clientHeight,
        overflow: getComputedStyle(nav).overflowY, inner: innerHeight, pageScrolled: scrollY > 0 };
    });
    eq([box.sidebar, box.brand >= 0, box.logout <= box.inner, box.overflow], [0, true, true, 'auto'], `${level}: sidebar fixed in the viewport with Sign out visible`);
    eq(box.scrollable, true, `${level}: all categories open: the navigation scrolls on its own`);

    // Small screens: every link reachable in a single column, nothing wider than the screen.
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(base + '/#master-schedule'); await page.reload(); await page.locator('#nav a[data-view="master-schedule"].active').waitFor();
    eq(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, `${level}: no horizontal overflow on a phone`);
    eq(await page.locator('.admin-nav-toggle[aria-expanded="true"] .admin-nav-text').allTextContents(), ['Section Management'], `${level}: phone opens the active category`);
    await page.locator('.admin-nav-toggle', { hasText: 'Facilities' }).click();
    await page.locator('#nav a[data-view="buildings-rooms"]').click(); await page.locator('#nav a[data-view="buildings-rooms"].active').waitFor();
    checks++;
    if (id === 300001) {
      await page.setViewportSize({ width: 1280, height: 800 });
      await page.goto(base + '/#holds'); await page.reload(); await page.locator('#nav a[data-view="holds"].active').waitFor();
      await page.screenshot({ path: (process.env.SIDEBAR_EVIDENCE || '/tmp') + '/admin-sidebar-desktop.png' });
      await page.setViewportSize({ width: 390, height: 844 }); await page.reload(); await page.locator('#nav a[data-view="holds"].active').waitFor();
      await page.screenshot({ path: (process.env.SIDEBAR_EVIDENCE || '/tmp') + '/admin-sidebar-phone.png' });
    }
    eq(errors, [], `${level}: no page errors`);
    await context.close();
  }

  // Other portals keep their existing sidebars (no Admin categories, same link order as the server list).
  for (const [id, role] of [[100001, 'Student'], [200001, 'Faculty'], [400092, 'StatDept']]) {
    const context = await browser.newContext(); const page = await context.newPage();
    await page.request.post(base + '/api/login', { data: { email: String(id), role, password: process.env.DEMO_PASSWORD } });
    const serverViews = (await (await page.request.get(base + '/api/views')).json()).views.map(v => v.id);
    await page.goto(base + '/'); await page.reload(); await page.locator('#nav a[data-view]').first().waitFor();
    eq(await page.locator('.admin-nav-group, .admin-nav-toggle, .admin-nav-icon').count(), 0, `${role}: no Admin categories`);
    const navIds = await page.locator('#nav a[data-view]').evaluateAll(as => as.map(a => a.dataset.view));
    eq(role === 'StatDept' ? navIds.sort() : navIds, role === 'StatDept' ? [...serverViews].sort() : serverViews, `${role}: sidebar links unchanged`);
    await context.close();
  }
  await browser.close();
  console.log(`PASS ${checks} Admin sidebar checks: all ${expected.flatMap(([, i]) => i).length} links kept with their routes and open for Read-Write and Read-Only admins; categories, icons, chevrons, Title Case; collapsed by default, active category opened on direct links and Back; keyboard; fixed sidebar with independent scrolling; phone layout; other portals unchanged.`);
})().catch(e => { console.error(e); process.exitCode = 1; });
