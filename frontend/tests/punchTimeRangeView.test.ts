import assert from 'node:assert/strict';
import { test } from 'node:test';

const view = await import('../src/lib/punchTimeRangeView.ts');

const atl = { id: 'R1', opens_at: '07:30:00', closes_at: '04:00:00', closes_next_day: true, effective_from: '2026-10-01', effective_to: null, created_by_user_id: 'U1' };

test('the stored next-day range is shown as stored', () => {
  assert.equal(view.clock(atl.opens_at), '07:30');
  assert.equal(view.describeRange(atl), '07:30 to 04:00 next day');
  assert.equal(view.describeRange({ opens_at: '06:00', closes_at: '23:00', closes_next_day: false }), '06:00 to 23:00 same day');
});

test('the range in force follows the applicable dates', () => {
  const ended = { ...atl, id: 'R0', effective_from: '2026-01-01', effective_to: '2026-09-30' };
  const later = { ...atl, id: 'R2', effective_from: '2026-12-01', effective_to: null };
  const closed = { ...atl, effective_to: '2026-11-30' };
  const rows = [ended, closed, later];
  assert.equal(view.rangeOn(rows, '2026-11-17')?.id, 'R1');
  assert.equal(view.rangeOn(rows, '2026-10-01')?.id, 'R1');
  assert.equal(view.rangeOn(rows, '2026-09-30')?.id, 'R0');
  assert.equal(view.rangeOn(rows, '2026-12-01')?.id, 'R2');
  assert.equal(view.rangeOn([atl], '2026-09-30'), null);
  assert.deepEqual(view.scheduledAfter(rows, '2026-11-17').map((row) => row.id), ['R2']);
  assert.deepEqual(rows.map((row) => view.historyState(row, '2026-11-17')), ['ended', 'in_force', 'scheduled']);
});

test('the company date uses the policy timezone', () => {
  const instant = new Date('2026-11-16T19:30:00Z');
  assert.equal(view.todayIn('Asia/Dhaka', instant), '2026-11-17');
  assert.equal(view.todayIn('UTC', instant), '2026-11-16');
});

test('a new draft starts from the range in force but never reuses its date', () => {
  const draft = view.draftFrom(atl);
  assert.deepEqual(draft, { opens_at: '07:30', closes_at: '04:00', closes_next_day: true, effective_from: '', effective_to: '' });
  assert.equal(view.isDirty(draft, draft), false);
  assert.equal(view.isDirty({ ...draft, effective_from: '2026-12-01' }, draft), true);
  assert.equal(view.isDirty({ ...draft, closes_next_day: false }, draft), true);
  assert.deepEqual(view.draftFrom(null), { opens_at: '', closes_at: '', closes_next_day: false, effective_from: '', effective_to: '' });
});

test('early feedback mirrors the server rules and the body omits an empty end date', () => {
  const base = view.draftFrom(atl);
  assert.ok(view.draftProblems(base).effective_from);
  assert.deepEqual(view.draftProblems({ ...base, effective_from: '2026-12-01' }), {});
  assert.ok(view.draftProblems({ ...base, effective_from: '2026-12-01', closes_at: '08:00' }).closes_at);
  assert.ok(view.draftProblems({ ...base, effective_from: '2026-12-01', closes_next_day: false }).closes_at);
  assert.deepEqual(view.draftProblems({ ...base, effective_from: '2026-12-01', closes_at: '23:00', closes_next_day: false }), {});
  assert.ok(view.draftProblems({ ...base, effective_from: '2026-12-01', effective_to: '2026-11-30' }).effective_to);
  assert.deepEqual(view.draftInput({ ...base, effective_from: '2026-12-01' }), { opens_at: '07:30', closes_at: '04:00', closes_next_day: true, effective_from: '2026-12-01' });
  assert.equal(view.draftInput({ ...base, effective_from: '2026-12-01', effective_to: '2026-12-31' }).effective_to, '2026-12-31');
  assert.equal('company_id' in view.draftInput(base), false);
});

test('shift punch time shows stored margins or the company range', () => {
  assert.equal(view.shiftPunchTimeLabel({ punch_before_start_minutes: 60, punch_after_end_minutes: 120 }), '60 min before start / 120 min after end');
  assert.equal(view.shiftPunchTimeLabel({ punch_before_start_minutes: 30, punch_after_end_minutes: 120 }), '30 min before start / 120 min after end');
  assert.equal(view.shiftPunchTimeLabel({ punch_before_start_minutes: null, punch_after_end_minutes: null }), 'Company range applies');
  assert.equal(view.shiftPunchTimeLabel({}), 'Company range applies');
  assert.equal(view.shiftPunchTimeLabel({ punch_before_start_minutes: 15, punch_after_end_minutes: null }), '15 min before start / until shift end');
});

test('correction fields are labelled', () => {
  assert.equal(view.correctionFieldsLabel('status_code'), 'Status code may be corrected');
  assert.equal(view.correctionFieldsLabel(''), 'No correction allowed');
  assert.equal(view.correctionFieldsLabel(undefined), 'No correction allowed');
});
