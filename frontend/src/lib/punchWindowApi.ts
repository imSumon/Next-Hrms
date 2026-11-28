/**
 * ATT-WINDOW-02B-3B: API client for the Attendance Punch Time Range.
 *
 * - The company always comes from the signed-in Laravel session; no request
 *   built here ever carries company_id or employee_id.
 * - The browser never calculates punch ranges: every range, verdict and
 *   finding is the server's answer, shown as returned.
 * - A 409 "confirmation required" answer is returned as a structured result.
 *   Nothing is retried automatically; only an explicit HR action may call
 *   savePunchWindowDefault(input, { confirmImpact: true }).
 * - Importing this module performs no request. It has no runtime imports, so
 *   it also runs under the plain Node test runner.
 */
import type { AttendanceSetup, PunchWindowDefaultRow } from './attendanceWorkflowApi';

export type { PunchWindowDefaultRow } from './attendanceWorkflowApi';

export type PunchWindowVerdict = 'PASS' | 'WARNING' | 'CONFLICT';

export type PunchWindowFindingSeverity = 'info' | 'warning' | 'conflict';

/** Known finding codes; an unknown future code is still accepted as a string. */
export type PunchWindowFindingCode =
  | 'SHIFT_STARTS_BEFORE_RANGE'
  | 'SHIFT_ENDS_AFTER_RANGE'
  | 'UNCOVERED_SHIFTS'
  | 'WINDOW_OVERLAP'
  | 'ONE_SIDED_SHIFT_PUNCH_TIME'
  | 'APPLICABLE_FROM_TOO_EARLY'
  | 'IN_FINALIZED_PERIOD'
  | 'DEFAULT_PERIOD_OVERLAP'
  | 'SHIFT_VERSION_OVERLAP'
  | 'SHIFT_PUNCH_TIME_TOO_LONG'
  | 'UNCOVERED_GAP'
  | 'NO_COMPANY_DEFAULT'
  | 'NEIGHBOURS_NOT_PROVIDED'
  | (string & {});

export type PunchWindowFinding = {
  code: PunchWindowFindingCode;
  severity: PunchWindowFindingSeverity;
  /** HR-friendly text from the server. WINDOW_OVERLAP is a possible overlap, never a confirmed refusal. */
  message: string;
};

export type PunchWindowAdjacentCheck = 'complete' | 'partial' | 'not_checked';

export type PunchWindowNeighbourStatus = 'checked' | 'not_provided' | 'not_needed' | 'no_shift_version';

export type PunchTimeRangeSource = 'shift_specific_punch_time' | 'company_default' | 'whole_calendar_day' | 'shift_hours_only';

export type AttendancePunchTimeRange = {
  /** ISO date-time with the company offset. */
  accept_punches_from: string;
  /** ISO date-time with the company offset; may fall on the next calendar day. */
  accept_punches_until: string;
  source: PunchTimeRangeSource;
  applicable_from_date: string | null;
  boundaries_inclusive: boolean;
};

export type PunchWindowNeighbour = {
  offset: -2 | -1 | 1 | 2;
  attendance_date: string;
  status: PunchWindowNeighbourStatus;
  shift_name?: string | null;
  window_overlap?: boolean;
} & Partial<AttendancePunchTimeRange>;

export type ProposedCompanyDefault = {
  accept_punches_from: string;
  accept_punches_until: string;
  until_next_day: boolean;
  applicable_from_date: string;
  applicable_until_date?: string | null;
};

export type ProposedShiftSpecificPunchTime = {
  minutes_before_start?: number | null;
  minutes_after_end?: number | null;
  applicable_from_date: string;
  applicable_until_date?: string | null;
};

type PreviewNeighbours = {
  previous_shift_id?: string | null;
  next_shift_id?: string | null;
  shift_two_days_before_id?: string | null;
  shift_two_days_after_id?: string | null;
};

type PreviewProposals = {
  proposed_company_default?: ProposedCompanyDefault | null;
  proposed_shift_specific_punch_time?: ProposedShiftSpecificPunchTime | null;
};

/** Exactly one of shift_id or shift_version_id. Proposals and neighbours are optional. */
export type PunchWindowPreviewRequest = { attendance_date: string } & PreviewNeighbours & PreviewProposals & (
  | { shift_id: string; shift_version_id?: never }
  | { shift_version_id: string; shift_id?: never }
);

export type PunchWindowPreview = {
  attendance_date: string;
  shift: {
    shift_id: string;
    shift_version_id: string;
    name: string | null;
    start: string;
    end: string;
    ends_next_day: boolean;
    applicable_from_date: string;
  };
  attendance_punch_time_range: AttendancePunchTimeRange;
  adjacent_check: PunchWindowAdjacentCheck;
  neighbours: PunchWindowNeighbour[];
  verdict: PunchWindowVerdict;
  findings: PunchWindowFinding[];
  uses_proposed_company_default: boolean;
  uses_proposed_shift_specific_punch_time: boolean;
  notes: string[];
};

export type SavePunchWindowDefaultInput = {
  /** HH:MM or HH:MM:SS: Accept Punches From. */
  opens_at: string;
  /** HH:MM or HH:MM:SS: Accept Punches Until. */
  closes_at: string;
  /** True when Accept Punches Until falls on the next day. */
  closes_next_day: boolean;
  /** Applicable From Date (YYYY-MM-DD). */
  effective_from: string;
  effective_to?: string | null;
};

/** Impact rows always have employee_id; names are present for punch-range impacts and may be absent elsewhere. */
export type PunchWindowImpactRow = {
  employee_id: string;
  work_date: string;
  generation_kind: string | null;
  employee_code?: string | null;
  display_name?: string | null;
};

export type SavePunchWindowDefaultResponse = AttendanceSetup & {
  punch_window_default: PunchWindowDefaultRow;
  impact: PunchWindowImpactRow[];
  warnings: string[];
};

export type PunchWindowResult<T> =
  | { status: 'ok'; body: T }
  | { status: 'unauthenticated' }
  | { status: 'forbidden'; message: string }
  | { status: 'not_found'; message: string }
  | { status: 'invalid'; message: string; errors: Record<string, string[]> }
  | { status: 'error'; message: string }
  | { status: 'aborted' };

/** Returned only by savePunchWindowDefault: the server needs HR to confirm the listed calculated days. */
export type PunchWindowConfirmationRequired = {
  status: 'confirmation_required';
  message: string;
  impact: PunchWindowImpactRow[];
  /** The exact input that was refused, for an explicit confirmed resubmission. */
  input: SavePunchWindowDefaultInput;
};

export type SavePunchWindowDefaultResult = PunchWindowResult<SavePunchWindowDefaultResponse> | PunchWindowConfirmationRequired;

export const punchWindowMessages = {
  unauthenticated: 'The Laravel session is not authenticated.',
  forbidden: 'Attendance setup needs the manage_attendance_setup grant for the active company.',
  notFound: 'That shift or shift version was not found in the active company.',
  error: 'The Attendance Punch Time Range could not be loaded or saved.',
};

const PREVIEW_PATH = '/api/attendance/setup/punch-window/preview';
const DEFAULTS_PATH = '/api/attendance/setup/punch-window-defaults';

const PREVIEW_FIELDS = [
  'attendance_date',
  'shift_id',
  'shift_version_id',
  'previous_shift_id',
  'next_shift_id',
  'shift_two_days_before_id',
  'shift_two_days_after_id',
  'proposed_company_default',
  'proposed_shift_specific_punch_time',
] as const;

const DEFAULT_FIELDS = ['opens_at', 'closes_at', 'closes_next_day', 'effective_from', 'effective_to'] as const;

/** Read-only preview. Nothing is saved; the server answers with ranges, findings and a verdict. */
export async function previewPunchWindow(input: PunchWindowPreviewRequest, signal?: AbortSignal): Promise<PunchWindowResult<PunchWindowPreview>> {
  const result = await request<PunchWindowPreview>(PREVIEW_PATH, pick(input, PREVIEW_FIELDS), signal);
  // The preview never asks for confirmation; an unexpected 409 is reported as an error.
  return result.status === 'impact' ? { status: 'error', message: result.message } : result;
}

/**
 * Save a company Attendance Punch Time Range. Without confirmImpact a 409
 * becomes a 'confirmation_required' result and nothing is resubmitted; HR must
 * explicitly confirm before calling again with { confirmImpact: true }.
 */
export async function savePunchWindowDefault(
  input: SavePunchWindowDefaultInput,
  options: { confirmImpact?: boolean; signal?: AbortSignal } = {},
): Promise<SavePunchWindowDefaultResult> {
  const body = pick(input, DEFAULT_FIELDS);
  if (options.confirmImpact === true) {
    body.confirm_impact = true;
  }
  const result = await request<SavePunchWindowDefaultResponse>(DEFAULTS_PATH, body, options.signal);
  if (result.status === 'impact') {
    return { status: 'confirmation_required', message: result.message, impact: result.impact, input: { ...input } };
  }

  return result;
}

/** Display label for an impact row: code and name when present, otherwise the employee id. */
export function impactEmployeeLabel(row: PunchWindowImpactRow): string {
  const parts = [row.employee_code, row.display_name].map((part) => (typeof part === 'string' ? part.trim() : '')).filter((part) => part !== '');

  return parts.length > 0 ? parts.join(' ') : row.employee_id;
}

/** Message for any non-ok result, for a notice or alert. */
export function punchWindowResultMessage(result: SavePunchWindowDefaultResult | PunchWindowResult<unknown>): string {
  switch (result.status) {
    case 'ok':
    case 'aborted':
      return '';
    case 'unauthenticated':
      return punchWindowMessages.unauthenticated;
    default:
      return result.message;
  }
}

type InternalResult<T> = PunchWindowResult<T> | { status: 'impact'; message: string; impact: PunchWindowImpactRow[] };

/** Only the named fields, without null or undefined values; company_id and employee_id are never copied. */
function pick(source: object, fields: readonly string[]): Record<string, unknown> {
  const values = source as Record<string, unknown>;
  const body: Record<string, unknown> = {};
  for (const field of fields) {
    const value = values[field];
    if (value !== undefined && value !== null) {
      body[field] = value;
    }
  }

  return body;
}

async function request<T>(path: string, body: Record<string, unknown>, signal?: AbortSignal): Promise<InternalResult<T>> {
  let response: Response;
  try {
    response = await fetch(path, {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...xsrfHeader() },
      credentials: 'same-origin',
      body: JSON.stringify(body),
      signal,
    });
  } catch (error) {
    if (isAbort(error)) {
      return { status: 'aborted' };
    }
    return { status: 'error', message: punchWindowMessages.error };
  }
  let payload: Record<string, unknown> = {};
  try {
    payload = (await response.json()) as Record<string, unknown>;
  } catch (error) {
    if (isAbort(error)) {
      return { status: 'aborted' };
    }
    payload = {};
  }
  const message = typeof payload.message === 'string' && payload.message !== '' ? payload.message : null;
  if (response.status === 401) {
    return { status: 'unauthenticated' };
  }
  if (response.status === 403) {
    return { status: 'forbidden', message: message ?? punchWindowMessages.forbidden };
  }
  if (response.status === 404) {
    return { status: 'not_found', message: punchWindowMessages.notFound };
  }
  if (response.status === 409 && Array.isArray(payload.impact)) {
    return { status: 'impact', message: message ?? punchWindowMessages.error, impact: impactRows(payload.impact) };
  }
  if (response.status === 422) {
    const errors = validationErrors(payload.errors);
    const flat = Object.values(errors).flat();
    return { status: 'invalid', message: flat.length > 0 ? flat.join(' ') : (message ?? punchWindowMessages.error), errors };
  }
  if (!response.ok) {
    return { status: 'error', message: message ?? punchWindowMessages.error };
  }

  return { status: 'ok', body: payload as T };
}

function impactRows(rows: unknown[]): PunchWindowImpactRow[] {
  return rows
    .filter((row): row is Record<string, unknown> => typeof row === 'object' && row !== null && typeof (row as Record<string, unknown>).employee_id === 'string')
    .map((row) => ({
      employee_id: row.employee_id as string,
      work_date: typeof row.work_date === 'string' ? row.work_date : '',
      generation_kind: typeof row.generation_kind === 'string' ? row.generation_kind : null,
      employee_code: typeof row.employee_code === 'string' ? row.employee_code : null,
      display_name: typeof row.display_name === 'string' ? row.display_name : null,
    }));
}

function validationErrors(value: unknown): Record<string, string[]> {
  if (typeof value !== 'object' || value === null) {
    return {};
  }
  const errors: Record<string, string[]> = {};
  for (const [field, messages] of Object.entries(value as Record<string, unknown>)) {
    const list = Array.isArray(messages) ? messages.filter((item): item is string => typeof item === 'string' && item !== '') : [];
    if (list.length > 0) {
      errors[field] = list;
    }
  }

  return errors;
}

function isAbort(error: unknown): boolean {
  return typeof error === 'object' && error !== null && (error as { name?: unknown }).name === 'AbortError';
}

function xsrfHeader(): Record<string, string> {
  if (typeof document === 'undefined') {
    return {};
  }
  const row = document.cookie.split('; ').find((part) => part.startsWith('XSRF-TOKEN='));
  if (!row) {
    return {};
  }
  const token = decodeURIComponent(row.slice('XSRF-TOKEN='.length));

  return token === '' ? {} : { 'X-XSRF-TOKEN': token };
}
