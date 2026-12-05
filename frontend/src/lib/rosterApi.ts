export type ImpactRow = { employee_id: string; work_date: string; generation_kind: string | null; employee_code?: string | null };

export type RosterResult<T> =
  | { status: 'ok'; body: T }
  | { status: 'unauthenticated' }
  | { status: 'forbidden'; message: string }
  | { status: 'invalid'; message: string }
  | { status: 'impact'; message: string; impact: ImpactRow[] }
  | { status: 'stale'; message: string; preview: unknown }
  | { status: 'error'; message: string }
  | { status: 'aborted' };

export type RosterOptions = {
  company_name: string;
  shifts: Array<{ id: string; name: string }>;
  departments: Array<{ id: string; name: string }>;
};

export type ShiftAssignmentRow = {
  id: string;
  employee_id: string;
  shift_id: string;
  effective_from: string | null;
  effective_to: string | null;
  dated: boolean;
  employee_code?: string | null;
  display_name?: string | null;
  shift_name?: string | null;
};

export type AssignmentOutcome = {
  assigned: ShiftAssignmentRow[];
  skipped: Array<{ employee_id: string; reason: string }>;
  impact: ImpactRow[];
};

export type RosterEntry = {
  id: string;
  employee_id: string;
  work_date: string;
  kind: 'shift' | 'off';
  shift_id: string | null;
  shift_name?: string | null;
  roster_state: 'draft' | 'published' | 'imported';
  published_at: string | null;
  /** ATT-FIX-03-F1 (D-H8-02): read-only; the date is outside the employee's employment (monthly view only). */
  outside_employment?: boolean;
};

export type RosterMonthView = {
  company_name: string;
  month: string;
  days: string[];
  lock_state: 'open' | 'locked';
  totals: { drafts: number; published: number; imported: number };
  employees: {
    data: Array<{
      id: string;
      employee_code: string;
      display_name: string;
      department_id: string | null;
      department_name: string | null;
      entries: Record<string, RosterEntry>;
      assignments: Array<{ id: string; shift_id: string; shift_name: string | null; effective_from: string | null; effective_to: string | null }>;
    }>;
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
};

export type MyRoster = {
  company_name: string;
  month: string;
  employee_code: string | null;
  display_name: string | null;
  future_visible: boolean;
  entries: Array<{
    work_date: string;
    weekday: string;
    kind: 'shift' | 'off';
    shift_name: string | null;
    start_time: string | null;
    end_time: string | null;
    crosses_midnight: boolean | null;
    roster_state: string;
  }>;
};

export const rosterMessages = {
  unauthenticated: 'The Laravel session is not authenticated.',
  forbidden: 'Roster management needs the manage_roster grant for the active company.',
  calendarForbidden: 'The company calendar needs the manage_attendance_setup grant for the active company.',
  error: 'The roster request could not be completed.',
};

function xsrfHeader(): Record<string, string> {
  const row = document.cookie.split('; ').find((part) => part.startsWith('XSRF-TOKEN='));
  if (!row) {
    return {};
  }
  const token = decodeURIComponent(row.slice('XSRF-TOKEN='.length));
  return token === '' ? {} : { 'X-XSRF-TOKEN': token };
}

async function request<T>(method: 'GET' | 'POST' | 'PUT', path: string, body?: Record<string, unknown>, signal?: AbortSignal, forbidden: string = rosterMessages.forbidden): Promise<RosterResult<T>> {
  let response: Response;
  try {
    response = await fetch(path, {
      method,
      headers: method === 'GET' ? { Accept: 'application/json' } : { Accept: 'application/json', 'Content-Type': 'application/json', ...xsrfHeader() },
      credentials: 'same-origin',
      body: method === 'GET' ? undefined : JSON.stringify(body ?? {}),
      signal,
    });
  } catch (error) {
    if (error instanceof DOMException && error.name === 'AbortError') {
      return { status: 'aborted' };
    }
    return { status: 'error', message: rosterMessages.error };
  }
  let payload: Record<string, unknown> = {};
  try {
    payload = (await response.json()) as Record<string, unknown>;
  } catch {
    payload = {};
  }
  const message = typeof payload.message === 'string' && payload.message !== '' ? payload.message : rosterMessages.error;
  if (response.status === 401) {
    return { status: 'unauthenticated' };
  }
  if (response.status === 403) {
    return { status: 'forbidden', message: typeof payload.message === 'string' ? (payload.action ? forbidden : payload.message) : forbidden };
  }
  if (response.status === 409 && Array.isArray(payload.impact)) {
    return { status: 'impact', message, impact: payload.impact as ImpactRow[] };
  }
  if (response.status === 409 && payload.stale === true) {
    return { status: 'stale', message, preview: payload.preview };
  }
  if (response.status === 422) {
    const errors = payload.errors && typeof payload.errors === 'object' ? Object.values(payload.errors as Record<string, unknown>).flat().filter((item): item is string => typeof item === 'string') : [];
    return { status: 'invalid', message: errors.length > 0 ? errors.join(' ') : message };
  }
  if (!response.ok) {
    return { status: 'error', message };
  }
  return { status: 'ok', body: payload as T };
}

export const apiRequest = request;

export function resultMessage(result: RosterResult<unknown>): string {
  if (result.status === 'ok' || result.status === 'aborted') {
    return '';
  }
  return result.status === 'unauthenticated' ? rosterMessages.unauthenticated : result.message;
}

export function fetchRosterOptions(signal?: AbortSignal) {
  return request<RosterOptions>('GET', '/api/roster/options', undefined, signal);
}

export function fetchShiftAssignments(employeeId: string | null, signal?: AbortSignal) {
  return request<{ data: ShiftAssignmentRow[] }>('GET', employeeId ? `/api/roster/assignments?employee_id=${encodeURIComponent(employeeId)}` : '/api/roster/assignments', undefined, signal);
}

export function assignShift(employeeIds: string[], shiftId: string, effectiveFrom: string, effectiveTo: string | null, confirmImpact: boolean) {
  return request<AssignmentOutcome>('POST', '/api/roster/assignments', { employee_ids: employeeIds, shift_id: shiftId, effective_from: effectiveFrom, effective_to: effectiveTo, confirm_impact: confirmImpact });
}

export function endShiftAssignment(assignmentId: string, effectiveTo: string, confirmImpact: boolean) {
  return request<{ assignment: ShiftAssignmentRow; impact: ImpactRow[] }>('POST', `/api/roster/assignments/${assignmentId}/end`, { effective_to: effectiveTo, confirm_impact: confirmImpact });
}

export function fetchRosterMonth(month: string, departmentId: string | null, page: number, signal?: AbortSignal) {
  const params = new URLSearchParams({ page: String(page) });
  if (departmentId) {
    params.set('department_id', departmentId);
  }
  return request<RosterMonthView>('GET', `/api/roster/months/${month}?${params.toString()}`, undefined, signal);
}

export function saveRosterDrafts(entries: Array<{ employee_id: string; work_date: string; kind: 'shift' | 'off'; shift_id?: string | null }>) {
  return request<{ saved: RosterEntry[]; skipped: Array<{ employee_id: string; work_date: string; reason: string }> }>('POST', '/api/roster/entries', { entries });
}

export function publishRosterEntries(entryIds: string[], confirmImpact: boolean) {
  return request<{ published: RosterEntry[]; skipped: Array<{ entry_id: string; reason: string }>; impact: ImpactRow[] }>('POST', '/api/roster/entries/publish', { entry_ids: entryIds, confirm_impact: confirmImpact });
}

export function discardRosterEntry(entryId: string) {
  return request<{ discarded: string }>('POST', `/api/roster/entries/${entryId}/discard`);
}

export function lockRosterMonth(month: string) {
  return request<{ month: string; lock_state: string }>('POST', `/api/roster/months/${month}/lock`);
}

export function reopenRosterMonth(month: string, reason: string) {
  return request<{ month: string; lock_state: string }>('POST', `/api/roster/months/${month}/reopen`, { reason });
}

export function fetchMyRoster(month: string, signal?: AbortSignal) {
  return request<MyRoster>('GET', `/api/my-roster?month=${encodeURIComponent(month)}`, undefined, signal);
}

export type CalendarDay = { id: string; calendar_date: string; day_kind: 'holiday' | 'working_day'; name: string };

export type WeeklyOffRule = { id: string; weekday: number; effective_from: string; effective_to: string | null };

export type CompanyCalendar = {
  company_name: string;
  year: number;
  days: CalendarDay[];
  weekly_off_rules: WeeklyOffRule[];
  status_codes: {
    holiday_status_code: string | null;
    holiday_attended_status_code: string | null;
    non_working_status_code: string | null;
    non_working_attended_status_code: string | null;
  };
};

export function fetchCompanyCalendar(year: number, signal?: AbortSignal) {
  return request<CompanyCalendar>('GET', `/api/attendance/calendar?year=${year}`, undefined, signal, rosterMessages.calendarForbidden);
}

export function saveCalendarDay(date: string, dayKind: CalendarDay['day_kind'], name: string, confirmImpact: boolean) {
  return request<{ day: CalendarDay; impact: ImpactRow[] }>('PUT', `/api/attendance/calendar/days/${date}`, { day_kind: dayKind, name, confirm_impact: confirmImpact }, undefined, rosterMessages.calendarForbidden);
}

export function removeCalendarDay(dayId: string, confirmImpact: boolean) {
  return request<{ removed: string; impact: ImpactRow[] }>('POST', `/api/attendance/calendar/days/${dayId}/remove`, { confirm_impact: confirmImpact }, undefined, rosterMessages.calendarForbidden);
}

export function addWeeklyOffRule(weekday: number, effectiveFrom: string, effectiveTo: string | null, confirmImpact: boolean) {
  return request<{ rule: WeeklyOffRule; impact: ImpactRow[] }>('POST', '/api/attendance/calendar/weekly-off-rules', { weekday, effective_from: effectiveFrom, effective_to: effectiveTo, confirm_impact: confirmImpact }, undefined, rosterMessages.calendarForbidden);
}

export function endWeeklyOffRule(ruleId: string, effectiveTo: string, confirmImpact: boolean) {
  return request<{ rule: WeeklyOffRule; impact: ImpactRow[] }>('POST', `/api/attendance/calendar/weekly-off-rules/${ruleId}/end`, { effective_to: effectiveTo, confirm_impact: confirmImpact }, undefined, rosterMessages.calendarForbidden);
}

export type RecalculationValues = {
  status_code: string | null;
  incomplete: boolean;
  late_seconds: number | null;
  early_seconds: number | null;
  day_kind: string | null;
  shift_version_id: string;
  leave_portion?: 'full' | 'first_half' | 'second_half' | 'combined' | null;
};

export type RecalculationDay = {
  employee_id: string;
  employee_code: string | null;
  display_name: string | null;
  work_date: string;
  current_version_id: string;
  current: (RecalculationValues & { generation_kind: string }) | null;
  proposed: RecalculationValues | null;
  outcome: 'change' | 'unchanged' | 'blocked' | 'error';
  reasons: string[];
};

export type RecalculationPreview = {
  company_name?: string;
  from: string;
  to: string;
  employee_ids: string[] | null;
  limit: number;
  totals: { selected: number; change: number; unchanged: number; blocked: number; error: number };
  days: RecalculationDay[];
  preview_token: string;
};

export type RecalculationRun = {
  operation_id: string;
  from: string;
  to: string;
  counts: { recalculated: number; skipped: number; blocked: number; failed: number };
  recalculated: Array<{ employee_id: string; work_date: string; previous_version_id: string; version_id: string }>;
  failed: Array<{ employee_id: string; work_date: string; reasons: string[] }>;
  blocked: Array<{ employee_id: string; work_date: string; reasons: string[] }>;
};

export function previewRecalculation(from: string, to: string, employeeIds: string[]) {
  return request<RecalculationPreview>('POST', '/api/attendance/recalculations/preview', { from, to, employee_ids: employeeIds.length > 0 ? employeeIds : null });
}

export function runRecalculation(from: string, to: string, employeeIds: string[], previewToken: string, reason: string) {
  return request<RecalculationRun>('POST', '/api/attendance/recalculations', { from, to, employee_ids: employeeIds.length > 0 ? employeeIds : null, preview_token: previewToken, reason });
}

export type BatchDay = {
  employee_id: string;
  employee_code: string | null;
  display_name: string | null;
  work_date: string;
  proposed: RecalculationValues | null;
  outcome: 'ready' | 'blocked' | 'error';
  reasons: string[];
};

export type BatchPreview = {
  company_name?: string;
  from: string;
  to: string;
  employee_ids: string[] | null;
  limit: number;
  totals: { expected: number; ready: number; already_calculated: number; blocked: number; error: number };
  days: BatchDay[];
  preview_token: string;
};

export type BatchRun = {
  operation_id: string;
  from: string;
  to: string;
  counts: { processed: number; skipped: number; blocked: number; failed: number };
  processed: Array<{ employee_id: string; work_date: string; version_id: string }>;
  failed: Array<{ employee_id: string; work_date: string; reasons: string[] }>;
  blocked: Array<{ employee_id: string; work_date: string; reasons: string[] }>;
};

export function previewBatch(from: string, to: string, employeeIds: string[]) {
  return request<BatchPreview>('POST', '/api/attendance/batches/preview', { from, to, employee_ids: employeeIds.length > 0 ? employeeIds : null });
}

export function runBatch(from: string, to: string, employeeIds: string[], previewToken: string, reason: string) {
  return request<BatchRun>('POST', '/api/attendance/batches', { from, to, employee_ids: employeeIds.length > 0 ? employeeIds : null, preview_token: previewToken, reason });
}

export function removeWeeklyOffRule(ruleId: string, confirmImpact: boolean) {
  return request<{ removed: string; impact: ImpactRow[] }>('POST', `/api/attendance/calendar/weekly-off-rules/${ruleId}/remove`, { confirm_impact: confirmImpact }, undefined, rosterMessages.calendarForbidden);
}

/** GAP-P1-WO-01: employee weekly-off assignments (weekday 0 = Sunday; [] = no weekly off). */
export type EmployeeWeeklyOffRow = {
  id: string;
  employee_id: string;
  employee_code: string | null;
  weekdays: number[];
  no_weekly_off: boolean;
  effective_from: string;
  effective_to: string | null;
  reason: string;
};

const weeklyOffForbidden = 'Employee weekly off needs the attendance setup grant in the active company.';

export function fetchEmployeeWeeklyOffs(signal?: AbortSignal): Promise<RosterResult<{ assignments: EmployeeWeeklyOffRow[] }>> {
  return request('GET', '/api/attendance/employee-weekly-offs', undefined, signal, weeklyOffForbidden);
}

export function assignEmployeeWeeklyOff(employeeIds: string[], weekdays: number[], from: string, to: string | null, reason: string, confirmImpact: boolean): Promise<RosterResult<{ assignments: EmployeeWeeklyOffRow[]; impact: ImpactRow[] }>> {
  return request('POST', '/api/attendance/employee-weekly-offs', { employee_ids: employeeIds, weekdays, effective_from: from, effective_to: to, reason, confirm_impact: confirmImpact }, undefined, weeklyOffForbidden);
}

export function endEmployeeWeeklyOff(id: string, effectiveTo: string, reason: string, confirmImpact: boolean): Promise<RosterResult<{ assignment: EmployeeWeeklyOffRow; impact: ImpactRow[] }>> {
  return request('POST', `/api/attendance/employee-weekly-offs/${encodeURIComponent(id)}/end`, { effective_to: effectiveTo, reason, confirm_impact: confirmImpact }, undefined, weeklyOffForbidden);
}
