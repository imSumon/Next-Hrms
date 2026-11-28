import assert from 'node:assert/strict';
import { test } from 'node:test';

const view = await import('../src/lib/punchAttributionView.ts');

const base = { earlier_work_date: '2026-10-05', later_work_date: '2026-10-06' };
const attribution = (state: 'submitted' | 'approved' | 'rejected', selected = '2026-10-05') => ({
  id: 'A1', employee_id: 'E1', punch_event_id: 'P1', earlier_work_date: base.earlier_work_date, later_work_date: base.later_work_date,
  selected_work_date: selected, state, reason: 'r', evidence: 'e', requested_by_user_id: 'U1', requested_at: null, decided_by_user_id: null, decided_at: null,
});

test('overlap state follows the active attribution', () => {
  assert.equal(view.overlapState({ attribution: null }), 'unresolved');
  assert.equal(view.overlapState({ attribution: attribution('submitted') }), 'submitted');
  assert.equal(view.overlapState({ attribution: attribution('approved', '2026-10-06') }), 'approved');
  assert.match(view.overlapStateLabel({ attribution: null }), /^Unresolved/);
  assert.equal(view.overlapStateLabel({ attribution: attribution('submitted', '2026-10-06') }), 'Waiting for independent review (requested for 2026-10-06)');
  assert.equal(view.overlapStateLabel({ attribution: attribution('approved', '2026-10-05') }), 'Approved for 2026-10-05');
});

test('only the two server-provided dates can be requested, with a reason and evidence', () => {
  assert.deepEqual(view.candidateDates(base), ['2026-10-05', '2026-10-06']);
  assert.deepEqual(view.requestProblems('2026-10-05', 'Handover', 'Gate register', base), []);
  assert.equal(view.requestProblems('2026-10-07', 'Handover', 'Gate register', base).length, 1);
  assert.equal(view.requestProblems('', '', ' ', base).length, 3);
});

test('the punch time is shown as recorded, without conversion', () => {
  assert.equal(view.punchLocalTime('2026-10-06T07:08:00+06:00'), '2026-10-06 07:08');
  assert.equal(view.punchLocalTime('not a time'), 'not a time');
});

test('the approval guidance is the exact approved wording and nothing is automatic', () => {
  assert.equal(view.approvalGuidance, 'Punch attribution approved. Recalculate the affected attendance dates before monthly closing. Any remaining missing punch requires separate documented recovery and independent approval.');
  assert.equal(view.decisionNotice({ state: 'approved', selected_work_date: '2026-10-05' }), view.approvalGuidance);
  assert.match(view.decisionNotice({ state: 'rejected', selected_work_date: '2026-10-05' }), /rejected/);
});

// ATT-CALC-UAT-18: the confirmation shows and submits exactly the reviewed values.
const overlap = { punch_event_id: 'P1', employee_id: 'E1', employee_code: 'ATL-1020', display_name: 'Babul Mia', event_at: '2026-10-06T07:08:00+06:00', ...base };
const filled = (date: string) => {
  let flow = view.startRequestFlow();
  flow = view.editDraft(flow, { selected: date });
  flow = view.editDraft(flow, { reason: '  Night shift handover  ' });
  return view.editDraft(flow, { evidence: 'Gate register page 12\nSupervisor sheet line 4' });
};

test('the confirmation contains the full reason and evidence', () => {
  const flow = view.reviewDraft(filled('2026-10-06'), overlap);
  const reviewed = view.confirmedPayload(flow);
  assert.ok(reviewed);
  const lines = Object.fromEntries(view.confirmationLines(overlap, reviewed).map((line) => [line.label, line.value]));
  assert.equal(lines.Reason, 'Night shift handover');
  assert.equal(lines['Supporting evidence'], 'Gate register page 12\nSupervisor sheet line 4');
  assert.equal(lines.Employee, 'ATL-1020 Babul Mia');
  assert.equal(lines['Electronic punch'], '2026-10-06 07:08');
  assert.equal(lines['Punch ID'], 'P1');
  assert.match(view.confirmationWarning, /independent reviewer must approve/);
});

test('the confirmation preserves the selected work date and locks the reviewed values', () => {
  const flow = view.reviewDraft(filled('2026-10-05'), overlap);
  assert.equal(flow.mode, 'confirming');
  assert.equal(view.confirmedPayload(flow)?.selectedWorkDate, '2026-10-05');
  const edited = view.editDraft(flow, { selected: '2026-10-06', reason: 'changed', evidence: 'changed' });
  assert.equal(edited, flow);
  assert.deepEqual(view.confirmedPayload(edited), { punchEventId: 'P1', selectedWorkDate: '2026-10-05', reason: 'Night shift handover', evidence: 'Gate register page 12\nSupervisor sheet line 4' });
});

test('editing after Back requires another review and confirmation', () => {
  const back = view.backToEditing(view.reviewDraft(filled('2026-10-05'), overlap));
  assert.equal(back.mode, 'editing');
  assert.equal(view.confirmedPayload(back), null);
  const edited = view.editDraft(back, { reason: '' });
  assert.equal(view.confirmedPayload(edited), null);
  const refused = view.reviewDraft(edited, overlap);
  assert.equal(refused.mode, 'editing');
  assert.deepEqual(refused.mode === 'editing' ? refused.problems : [], ['A reason is required.']);
  const again = view.reviewDraft(view.editDraft(refused, { reason: 'Corrected reason' }), overlap);
  assert.equal(view.confirmedPayload(again)?.reason, 'Corrected reason');
});

test('Back never produces a submission payload', () => {
  const calls: unknown[] = [];
  const send = (flow: ReturnType<typeof view.startRequestFlow>) => { const payload = view.confirmedPayload(flow); if (payload !== null) calls.push(payload); };
  send(view.startRequestFlow());
  send(filled('2026-10-06'));
  send(view.backToEditing(view.reviewDraft(filled('2026-10-06'), overlap)));
  assert.equal(calls.length, 0);
  send(view.reviewDraft(filled('2026-10-06'), overlap));
  assert.equal(calls.length, 1);
});

// ATT-CALC-UAT-19: the requester is shown by name with the identifier, or by identifier alone.
test('the requester is shown by name together with the user identifier', () => {
  assert.equal(view.requesterLabel({ requested_by_user_id: 'U1', requested_by_name: 'UAT Attendance Operator' }), 'UAT Attendance Operator (user U1)');
  assert.equal(view.requesterLabel({ requested_by_user_id: 'U1', requested_by_name: null }), 'user U1');
  assert.equal(view.requesterLabel({ requested_by_user_id: 'U1', requested_by_name: '  ' }), 'user U1');
});
