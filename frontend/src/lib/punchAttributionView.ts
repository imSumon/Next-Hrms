/**
 * ATT-CALC-UAT-14: display helpers for punch attribution. Pure functions with
 * type-only imports, so the plain Node test runner can load them. The server
 * decides every candidate date, permission and outcome; nothing here does.
 */
import type { PunchAttributionRow, PunchOverlapRow } from './attendanceWorkflowApi';

/** Shown after an approval (Gate 6B-3, step 6). Nothing is recalculated or requested automatically. */
export const approvalGuidance = 'Punch attribution approved. Recalculate the affected attendance dates before monthly closing. Any remaining missing punch requires separate documented recovery and independent approval.';

export type OverlapState = 'unresolved' | 'submitted' | 'approved';

export function overlapState(row: Pick<PunchOverlapRow, 'attribution'>): OverlapState {
  if (row.attribution === null) {
    return 'unresolved';
  }
  return row.attribution.state === 'approved' ? 'approved' : 'submitted';
}

export function overlapStateLabel(row: Pick<PunchOverlapRow, 'attribution'>): string {
  switch (overlapState(row)) {
    case 'unresolved':
      return 'Unresolved — both dates are refused until an attribution is approved';
    case 'submitted':
      return `Waiting for independent review (requested for ${row.attribution?.selected_work_date ?? '—'})`;
    default:
      return `Approved for ${row.attribution?.selected_work_date ?? '—'}`;
  }
}

/** The two server-provided candidate dates, in order. */
export function candidateDates(row: Pick<PunchOverlapRow, 'earlier_work_date' | 'later_work_date'>): [string, string] {
  return [row.earlier_work_date, row.later_work_date];
}

/** Local wall-clock text of an ISO date-time with offset (for example 2026-10-06 07:08), without converting it. */
export function punchLocalTime(eventAt: string): string {
  const match = /^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})(:\d{2})?/.exec(eventAt);
  return match ? `${match[1]} ${match[2]}` : eventAt;
}

/** Client-side completeness only; the server validates everything again. */
export function requestProblems(selectedWorkDate: string, reason: string, evidence: string, row: Pick<PunchOverlapRow, 'earlier_work_date' | 'later_work_date'>): string[] {
  const problems: string[] = [];
  if (!candidateDates(row).includes(selectedWorkDate)) {
    problems.push('Choose one of the two attendance dates.');
  }
  if (reason.trim() === '') {
    problems.push('A reason is required.');
  }
  if (evidence.trim() === '') {
    problems.push('Supporting evidence is required.');
  }
  return problems;
}

/** ATT-CALC-UAT-19: the requester's name with the user identifier, or the identifier alone. */
export function requesterLabel(attribution: Pick<PunchAttributionRow, 'requested_by_user_id'> & { requested_by_name?: string | null }): string {
  const name = attribution.requested_by_name?.trim() ?? '';
  return name === '' ? `user ${attribution.requested_by_user_id}` : `${name} (user ${attribution.requested_by_user_id})`;
}

/** ATT-CALC-UAT-18: the operator's draft and the exact values reviewed in the confirmation. */
export type AttributionDraft = { selected: string; reason: string; evidence: string };
export type ReviewedAttribution = { punchEventId: string; selectedWorkDate: string; reason: string; evidence: string };
export type RequestFlow =
  | { mode: 'editing'; draft: AttributionDraft; problems: string[] }
  | { mode: 'confirming'; draft: AttributionDraft; reviewed: ReviewedAttribution };

export function startRequestFlow(): RequestFlow {
  return { mode: 'editing', draft: { selected: '', reason: '', evidence: '' }, problems: [] };
}

/** Edits apply only while editing; the reviewed values are locked during confirmation. */
export function editDraft(flow: RequestFlow, patch: Partial<AttributionDraft>): RequestFlow {
  if (flow.mode === 'confirming') {
    return flow;
  }
  return { mode: 'editing', draft: { ...flow.draft, ...patch }, problems: flow.problems };
}

/** Validates the draft and, when complete, fixes the exact values that the confirmation shows and submits. */
export function reviewDraft(flow: RequestFlow, row: Pick<PunchOverlapRow, 'punch_event_id' | 'earlier_work_date' | 'later_work_date'>): RequestFlow {
  if (flow.mode === 'confirming') {
    return flow;
  }
  const { selected, reason, evidence } = flow.draft;
  const problems = requestProblems(selected, reason, evidence, row);
  if (problems.length > 0) {
    return { mode: 'editing', draft: flow.draft, problems };
  }
  return { mode: 'confirming', draft: flow.draft, reviewed: { punchEventId: row.punch_event_id, selectedWorkDate: selected, reason: reason.trim(), evidence: evidence.trim() } };
}

/** Back keeps the draft for editing; nothing is submitted and the next submission needs a new review. */
export function backToEditing(flow: RequestFlow): RequestFlow {
  return { mode: 'editing', draft: flow.draft, problems: [] };
}

/** The values to submit: only the reviewed values, and only while the confirmation is open. */
export function confirmedPayload(flow: RequestFlow): ReviewedAttribution | null {
  return flow.mode === 'confirming' ? flow.reviewed : null;
}

/** Every field the operator confirms, in full. */
export function confirmationLines(row: Pick<PunchOverlapRow, 'employee_code' | 'employee_id' | 'display_name' | 'event_at' | 'punch_event_id'>, reviewed: ReviewedAttribution): Array<{ label: string; value: string }> {
  return [
    { label: 'Employee', value: `${row.employee_code ?? row.employee_id}${row.display_name ? ` ${row.display_name}` : ''}` },
    { label: 'Electronic punch', value: punchLocalTime(row.event_at) },
    { label: 'Punch ID', value: reviewed.punchEventId },
    { label: 'Attendance work date', value: reviewed.selectedWorkDate },
    { label: 'Reason', value: reviewed.reason },
    { label: 'Supporting evidence', value: reviewed.evidence },
  ];
}

export const confirmationWarning = 'An independent reviewer must approve this request before it has any effect. The punch is not changed, nothing is recalculated, and the other date\'s missing side needs its own evidenced missing-punch request.';

export function decisionNotice(row: Pick<PunchAttributionRow, 'state' | 'selected_work_date'>): string {
  return row.state === 'approved'
    ? approvalGuidance
    : `Punch attribution rejected. Both dates stay refused until a new request is approved.`;
}
