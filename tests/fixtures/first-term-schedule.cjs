// A full-time first-term Spring 2027 schedule for a newly created student: three 3-credit 1000-level
// courses without prerequisites, then a four-credit lab course (13 credits), with no time conflicts.
// The plain seed keeps its inspected sections; rebuilt academic data (Fall 2022 present) uses open
// sections with the same properties. Returns [[CRN, cumulative credits], ...] in the order to add them.
const assert = require('node:assert/strict');

module.exports = function firstTermSchedule(sql, { genEd = false } = {}) {
  // genEd: every course is a General Education option, one per category.
  if (sql("SELECT COUNT(*) FROM Semester WHERE semester_ID='FA22'") !== '1') return [[10611, 3], [10555, 6], [10612, 9], [10579, 13]];
  const meets = JSON.parse(sql(`SELECT JSON_ARRAYAGG(JSON_OBJECT('crn',m.CRN,'day',d.day_ID,'s',TIME_TO_SEC(p.start_Time),'e',TIME_TO_SEC(p.end_Time)))
    FROM (SELECT CRN, time_Slot_ID FROM Course_Section WHERE semester_ID='SP27'
          UNION ALL SELECT l.CRN, l.time_Slot_ID FROM Course_Section_Lab l JOIN Course_Section cs USING (CRN) WHERE cs.semester_ID='SP27') m
    JOIN Time_Slot_Day d USING (time_Slot_ID) JOIN Time_Slot_Period tp USING (time_Slot_ID) JOIN Period p USING (period_ID)`));
  const clash = (a, b) => meets.some(x => x.crn === a && meets.some(y => y.crn === b && y.day === x.day && x.s < y.e && y.s < x.e));
  const cands = sql(`SELECT cs.CRN, cs.course_ID, c.course_Credits FROM Course_Section cs JOIN Course c USING (course_ID)
    WHERE cs.semester_ID='SP27' AND c.course_Type='Undergraduate' AND cs.available_Seats > 1 AND c.course_ID REGEXP '^[A-Z]+1'
      AND NOT EXISTS (SELECT 1 FROM Course_Prerequisite p WHERE p.course_ID = c.course_ID)
    ORDER BY c.course_Credits, cs.course_ID, cs.CRN`).split('\n').map(l => l.split('\t')).map(([crn, code, cr]) => ({ crn: Number(crn), code, cr: Number(cr) }));
  const category = Object.fromEntries(sql('SELECT course_ID, MIN(requirement_ID) FROM Gen_Ed_Requirement_Course GROUP BY course_ID').split('\n').map(l => l.split('\t')));
  // Backtracking search for one four-credit lab course and three 3-credit courses that fit together.
  const fits = (c, picked) => (!genEd || category[c.code]) && !picked.some(p => p.code === c.code
    || (genEd && category[p.code] === category[c.code]) || clash(p.crn, c.crn) || clash(c.crn, p.crn));
  const search = (wants, picked) => {
    if (!wants.length) return picked;
    for (const c of cands) if (c.cr === wants[0] && fits(c, picked)) { const done = search(wants.slice(1), [...picked, c]); if (done) return done; }
    return null;
  };
  const picked = search([4, 3, 3, 3], []);
  assert.ok(picked, 'No conflict-free open first-term schedule of one lab course and three 3-credit courses');
  picked.push(picked.shift()); // three 3-credit courses first, the lab course last
  let total = 0;
  return picked.map(c => [c.crn, total += c.cr]);
};

// Open, mutually conflict-free Spring 2027 sections (lab meetings included) for the given courses, also free of
// conflicts with already chosen CRNs. Used only on rebuilt academic data.
module.exports.pick = function pick(sql, codes, alongside = []) {
  const meets = JSON.parse(sql(`SELECT JSON_ARRAYAGG(JSON_OBJECT('crn',m.CRN,'day',d.day_ID,'s',TIME_TO_SEC(p.start_Time),'e',TIME_TO_SEC(p.end_Time)))
    FROM (SELECT CRN, time_Slot_ID FROM Course_Section WHERE semester_ID='SP27'
          UNION ALL SELECT l.CRN, l.time_Slot_ID FROM Course_Section_Lab l JOIN Course_Section cs USING (CRN) WHERE cs.semester_ID='SP27') m
    JOIN Time_Slot_Day d USING (time_Slot_ID) JOIN Time_Slot_Period tp USING (time_Slot_ID) JOIN Period p USING (period_ID)`));
  const clash = (a, b) => meets.some(x => x.crn === a && meets.some(y => y.crn === b && y.day === x.day && x.s < y.e && y.s < x.e));
  const open = code => sql(`SELECT CRN FROM Course_Section WHERE semester_ID='SP27' AND course_ID='${code}' AND available_Seats > 0 ORDER BY available_Seats DESC, CRN`).split('\n').filter(Boolean).map(Number);
  const search = (rest, chosen) => {
    if (!rest.length) return chosen;
    for (const crn of open(rest[0])) if (![...alongside, ...chosen].some(c => clash(c, crn) || clash(crn, c))) { const done = search(rest.slice(1), [...chosen, crn]); if (done) return done; }
    return null;
  };
  const found = search(codes, []);
  assert.ok(found, 'No open conflict-free Spring 2027 sections for ' + codes.join(', '));
  return found;
};

// Open, conflict-free Spring 2027 sections of 1000-level courses without prerequisites outside one department,
// matching the given credit pattern in order and free of conflicts with already chosen CRNs. Rebuilt data only.
module.exports.fill = function fill(sql, credits, alongside = [], excludeDept = '') {
  const meets = JSON.parse(sql(`SELECT JSON_ARRAYAGG(JSON_OBJECT('crn',m.CRN,'day',d.day_ID,'s',TIME_TO_SEC(p.start_Time),'e',TIME_TO_SEC(p.end_Time)))
    FROM (SELECT CRN, time_Slot_ID FROM Course_Section WHERE semester_ID='SP27'
          UNION ALL SELECT l.CRN, l.time_Slot_ID FROM Course_Section_Lab l JOIN Course_Section cs USING (CRN) WHERE cs.semester_ID='SP27') m
    JOIN Time_Slot_Day d USING (time_Slot_ID) JOIN Time_Slot_Period tp USING (time_Slot_ID) JOIN Period p USING (period_ID)`));
  const clash = (a, b) => meets.some(x => x.crn === a && meets.some(y => y.crn === b && y.day === x.day && x.s < y.e && y.s < x.e));
  const cands = sql(`SELECT cs.CRN, cs.course_ID, c.course_Credits FROM Course_Section cs JOIN Course c USING (course_ID)
    WHERE cs.semester_ID='SP27' AND c.course_Type='Undergraduate' AND cs.available_Seats > 0 AND c.course_ID REGEXP '^[A-Z]+1'
      AND c.dept_ID <> '${excludeDept}' AND NOT EXISTS (SELECT 1 FROM Course_Prerequisite p WHERE p.course_ID = c.course_ID)
    ORDER BY cs.available_Seats DESC, cs.CRN`).split('\n').map(l => l.split('\t')).map(([crn, code, cr]) => ({ crn: Number(crn), code, cr: Number(cr) }));
  const search = (wants, picked) => {
    if (!wants.length) return picked;
    for (const c of cands) if (c.cr === wants[0] && !picked.some(p => p.code === c.code)
      && ![...alongside, ...picked.map(p => p.crn)].some(x => clash(x, c.crn) || clash(c.crn, x))) {
      const done = search(wants.slice(1), [...picked, c]); if (done) return done;
    }
    return null;
  };
  const found = search(credits, []);
  assert.ok(found, `No open conflict-free Spring 2027 sections for credits ${credits.join(', ')}`);
  return found.map(c => c.crn);
};
