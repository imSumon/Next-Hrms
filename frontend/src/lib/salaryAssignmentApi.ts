/**
 * PAY-M1c-2: Employee Salary API client for the five existing salary
 * assignment endpoints. Same-origin session requests; mutations send JSON with
 * the X-XSRF-TOKEN header, never query parameters, and are never retried.
 * Every mutation carries expected_latest_version and expected_latest_state
 * (D-C03B). Amounts stay decimal strings; totals use exact integer minor units.
 * Only fixed or server-approved messages reach the UI.
 */

export type AssignmentState = 'current' | 'closed' | 'voided';

export type AssignmentLine = { pay_component_id: string; monthly_amount: string };

export type SalaryAssignment = {
  id: string;
  employee_id: string;
  employment_episode_id: string;
  version: number;
  previous_assignment_id: string | null;
  state: AssignmentState;
  effective_from_inclusive: string;
  effective_until_inclusive: string | null;
  currency: string;
  source: string;
  reason: string | null;
  voided_at: string | null;
  void_reason: string | null;
  line_count: number;
  lines: AssignmentLine[];
};

export type SalaryHistory = {
  employee_id: string;
  latest_version: number | null;
  latest_state: AssignmentState | null;
  versions: SalaryAssignment[];
};

export type SalaryValidity = { employee_id: string; date: string; assignment: SalaryAssignment | null };

/** The concurrency pair a change is based on: both null when the employee had no salary version. */
export type ExpectedLatest = { expected_latest_version: number | null; expected_latest_state: AssignmentState | null };

export type AssignmentInput = ExpectedLatest & {
  employee_id: string;
  employment_episode_id: string;
  effective_from_inclusive: string;
  reason: string;
  lines: AssignmentLine[];
};

export type ReactivationInput = ExpectedLatest & {
  employee_id: string;
  restore_from_assignment_id: string;
  effective_from_inclusive: string;
  reason: string;
  lines: AssignmentLine[];
};

export type AssignmentResult<T> =
  | { status: 'ok'; body: T }
  | { status: 'unauthenticated'; message: string }
  | { status: 'forbidden'; message: string }
  | { status: 'not_found'; message: string }
  | { status: 'invalid'; errors: Record<string, string[]> }
  | { status: 'conflict'; message: string }
  | { status: 'session_expired'; message: string }
  | { status: 'rate_limited'; message: string }
  | { status: 'error'; message: string }
  | { status: 'aborted' };

export const assignmentMessages = {
  unauthenticated: 'Your session has ended. Sign in again to continue.',
  forbidden: 'You do not have access to employee salaries in the active company.',
  notFound: 'This record is no longer available. Reload the salary history.',
  conflict: 'The salary assignment changed since it was loaded. Reload and try again.',
  sessionExpired: 'The page security token has expired. Reload the page and try again.',
  rateLimited: 'Too many requests. Wait a moment and try again.',
  readError: 'The salary information could not be loaded. Try again.',
  saveError: 'The salary change could not be saved. Try again.',
};

export function expectedFrom(history: Pick<SalaryHistory, 'latest_version' | 'latest_state'>): ExpectedLatest {
  return { expected_latest_version: history.latest_version, expected_latest_state: history.latest_state };
}

export function fetchSalaryHistory(employeeId: string, signal?: AbortSignal): Promise<AssignmentResult<SalaryHistory>> {
  return request(`/api/payroll/salary-assignments?employee_id=${encodeURIComponent(employeeId)}`, 'GET', undefined, signal, parseHistory);
}

export function fetchSalaryValidOn(employeeId: string, date: string, signal?: AbortSignal): Promise<AssignmentResult<SalaryValidity>> {
  return request(`/api/payroll/salary-assignments/valid-on?employee_id=${encodeURIComponent(employeeId)}&date=${encodeURIComponent(date)}`, 'GET', undefined, signal, parseValidity);
}

export function assignSalary(input: AssignmentInput): Promise<AssignmentResult<SalaryAssignment>> {
  return request('/api/payroll/salary-assignments', 'POST', input, undefined, parseAssignment);
}

export function reactivateSalary(input: ReactivationInput): Promise<AssignmentResult<SalaryAssignment>> {
  return request('/api/payroll/salary-assignments/reactivate', 'POST', input, undefined, parseAssignment);
}

export function voidSalary(assignmentId: string, input: ExpectedLatest & { reason: string }): Promise<AssignmentResult<SalaryAssignment>> {
  return request(`/api/payroll/salary-assignments/${encodeURIComponent(assignmentId)}/void`, 'POST', input, undefined, parseAssignment);
}

// ------------------------------------------------------------------------------------------- Company-wide status (PAY-M1c-3B)

export type SalaryCoverageStatus = 'valid_assignment' | 'no_salary_history' | 'history_without_valid_assignment';

export const salaryCoverageStatuses: SalaryCoverageStatus[] = ['valid_assignment', 'no_salary_history', 'history_without_valid_assignment'];

export const statusPageSizes = [15, 25, 50, 100] as const;

/** One employee in the report. No salary amounts, lines or reasons exist in this contract. */
export type SalaryStatusRow = {
  employee_id: string;
  employee_code: string;
  employee_name: string;
  employment_episode_id: string;
  joining_date: string;
  last_working_date: string | null;
  episode_status: string;
  employment_episode_conflict: boolean;
  current_department_id: string | null;
  current_department_name: string | null;
  salary_status: SalaryCoverageStatus;
  latest_version: number | null;
  latest_state: AssignmentState | null;
  valid_version: number | null;
  valid_effective_from: string | null;
};

export type SalaryStatusReport = {
  as_of: string;
  as_of_basis: 'requested' | 'company_local_default';
  population: string;
  summary: { scope: string; total: number; valid_assignment: number; no_salary_history: number; history_without_valid_assignment: number };
  data: SalaryStatusRow[];
  current_page: number;
  per_page: number;
  total: number;
  last_page: number;
  from: number | null;
  to: number | null;
};

export type SalaryStatusQuery = {
  as_of: string | null;
  search: string;
  department_id: string | null;
  status: SalaryCoverageStatus | null;
  page: number;
  per_page: number;
};

/** Empty filters are left out, so the server applies its own defaults (for example the company-local date). */
export function fetchSalaryAssignmentStatus(query: SalaryStatusQuery, signal?: AbortSignal): Promise<AssignmentResult<SalaryStatusReport>> {
  const params = new URLSearchParams();
  if (query.as_of) {
    params.set('as_of', query.as_of);
  }
  if (query.search.trim() !== '') {
    params.set('search', query.search.trim());
  }
  if (query.department_id) {
    params.set('department_id', query.department_id);
  }
  if (query.status) {
    params.set('status', query.status);
  }
  if (query.page > 1) {
    params.set('page', String(query.page));
  }
  if (query.per_page !== statusPageSizes[0]) {
    params.set('per_page', String(query.per_page));
  }
  const suffix = params.toString();
  return request(`/api/payroll/salary-assignments/status${suffix === '' ? '' : `?${suffix}`}`, 'GET', undefined, signal, parseStatusReport);
}

// ------------------------------------------------------------------------------------------- Exact money

/** Same rule as the backend: up to 12 digits, optionally 1 or 2 decimal places, no sign or spaces. */
export const amountPattern = /^\d{1,12}(\.\d{1,2})?$/;

/** An amount string as integer minor units (paisa), or null when it is not a valid amount. No floating point. */
export function toMinor(amount: string): bigint | null {
  if (!amountPattern.test(amount)) {
    return null;
  }
  const [whole, fraction = ''] = amount.split('.');
  return BigInt(whole) * 100n + BigInt(fraction.padEnd(2, '0'));
}

/** Minor units as a grouped decimal string with two decimals, for display only. */
export function formatMinor(minor: bigint): string {
  const negative = minor < 0n;
  const absolute = negative ? -minor : minor;
  const whole = (absolute / 100n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  const fraction = (absolute % 100n).toString().padStart(2, '0');
  return `${negative ? '-' : ''}${whole}.${fraction}`;
}

// ------------------------------------------------------------------------------------------- Request

async function request<T>(
  path: string,
  method: 'GET' | 'POST',
  body: unknown,
  signal: AbortSignal | undefined,
  parse: (value: unknown) => T | null,
): Promise<AssignmentResult<T>> {
  const failure = method === 'GET' ? assignmentMessages.readError : assignmentMessages.saveError;
  let response: Response;
  try {
    response = await fetch(path, {
      method,
      headers: {
        Accept: 'application/json',
        ...(body === undefined ? {} : { 'Content-Type': 'application/json', ...xsrfHeader() }),
      },
      credentials: 'same-origin',
      body: body === undefined ? undefined : JSON.stringify(body),
      signal,
    });
  } catch (error) {
    if (error instanceof DOMException && error.name === 'AbortError') {
      return { status: 'aborted' };
    }
    return { status: 'error', message: failure };
  }

  switch (response.status) {
    case 401:
      return { status: 'unauthenticated', message: assignmentMessages.unauthenticated };
    case 403:
      return { status: 'forbidden', message: assignmentMessages.forbidden };
    case 404:
      return { status: 'not_found', message: assignmentMessages.notFound };
    case 409:
      return { status: 'conflict', message: assignmentMessages.conflict };
    case 419:
      return { status: 'session_expired', message: assignmentMessages.sessionExpired };
    case 422:
      return { status: 'invalid', errors: await validationErrors(response) };
    case 429:
      return { status: 'rate_limited', message: assignmentMessages.rateLimited };
  }
  if (!response.ok) {
    return { status: 'error', message: failure };
  }
  try {
    const parsed = parse(await response.json());
    return parsed === null ? { status: 'error', message: failure } : { status: 'ok', body: parsed };
  } catch (error) {
    if (error instanceof DOMException && error.name === 'AbortError') {
      return { status: 'aborted' };
    }
    return { status: 'error', message: failure };
  }
}

/** Field errors from a salary 422. The backend only returns server-defined keys with safe messages. */
async function validationErrors(response: Response): Promise<Record<string, string[]>> {
  try {
    const body: unknown = await response.json();
    const errors: Record<string, string[]> = {};
    if (isRecord(body) && isRecord(body.errors)) {
      for (const [field, messages] of Object.entries(body.errors)) {
        if (Array.isArray(messages)) {
          const text = messages.filter((message): message is string => typeof message === 'string' && message !== '');
          if (text.length > 0) {
            errors[field] = text;
          }
        }
      }
    }
    return Object.keys(errors).length > 0 ? errors : { request: [assignmentMessages.saveError] };
  } catch {
    return { request: [assignmentMessages.saveError] };
  }
}

function xsrfHeader(): Record<string, string> {
  const row = document.cookie.split('; ').find((part) => part.startsWith('XSRF-TOKEN='));
  if (!row) {
    return {};
  }
  const token = decodeURIComponent(row.slice('XSRF-TOKEN='.length));
  return token === '' ? {} : { 'X-XSRF-TOKEN': token };
}

// ------------------------------------------------------------------------------------------- Parsing

const states = ['current', 'closed', 'voided'];

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function nullableString(value: unknown): value is string | null {
  return value === null || typeof value === 'string';
}

function parseLine(value: unknown): AssignmentLine | null {
  if (!isRecord(value) || typeof value.pay_component_id !== 'string' || typeof value.monthly_amount !== 'string' || !amountPattern.test(value.monthly_amount)) {
    return null;
  }
  return { pay_component_id: value.pay_component_id, monthly_amount: value.monthly_amount };
}

function parseAssignment(value: unknown): SalaryAssignment | null {
  if (!isRecord(value) || !Array.isArray(value.lines)) {
    return null;
  }
  const v = value;
  if (typeof v.id !== 'string' || typeof v.employee_id !== 'string' || typeof v.employment_episode_id !== 'string' || typeof v.version !== 'number'
    || !nullableString(v.previous_assignment_id) || typeof v.state !== 'string' || !states.includes(v.state) || typeof v.effective_from_inclusive !== 'string'
    || !nullableString(v.effective_until_inclusive) || typeof v.currency !== 'string' || typeof v.source !== 'string' || !nullableString(v.reason)
    || !nullableString(v.voided_at) || !nullableString(v.void_reason) || typeof v.line_count !== 'number') {
    return null;
  }
  const lines: AssignmentLine[] = [];
  for (const item of v.lines as unknown[]) {
    const line = parseLine(item);
    if (line === null) {
      return null;
    }
    lines.push(line);
  }
  return {
    id: v.id, employee_id: v.employee_id, employment_episode_id: v.employment_episode_id, version: v.version, previous_assignment_id: v.previous_assignment_id,
    state: v.state as AssignmentState, effective_from_inclusive: v.effective_from_inclusive, effective_until_inclusive: v.effective_until_inclusive,
    currency: v.currency, source: v.source, reason: v.reason, voided_at: v.voided_at, void_reason: v.void_reason, line_count: v.line_count, lines,
  };
}

function parseHistory(value: unknown): SalaryHistory | null {
  if (!isRecord(value) || typeof value.employee_id !== 'string' || !Array.isArray(value.data)) {
    return null;
  }
  const latestVersion = value.latest_version;
  const latestState = value.latest_state;
  if (!(latestVersion === null || typeof latestVersion === 'number') || !(latestState === null || (typeof latestState === 'string' && states.includes(latestState)))) {
    return null;
  }
  const versions: SalaryAssignment[] = [];
  for (const item of value.data as unknown[]) {
    const row = parseAssignment(item);
    if (row === null) {
      return null;
    }
    versions.push(row);
  }
  versions.sort((a, b) => a.version - b.version);
  return { employee_id: value.employee_id, latest_version: latestVersion, latest_state: latestState as AssignmentState | null, versions };
}

function nullableInt(value: unknown): value is number | null {
  return value === null || (typeof value === 'number' && Number.isInteger(value));
}

function parseStatusRow(value: unknown): SalaryStatusRow | null {
  if (!isRecord(value)) {
    return null;
  }
  const v = value;
  if (typeof v.employee_id !== 'string' || typeof v.employee_code !== 'string' || typeof v.employee_name !== 'string' || typeof v.employment_episode_id !== 'string'
    || typeof v.joining_date !== 'string' || !nullableString(v.last_working_date) || typeof v.episode_status !== 'string' || typeof v.employment_episode_conflict !== 'boolean'
    || !nullableString(v.current_department_id) || !nullableString(v.current_department_name) || typeof v.salary_status !== 'string'
    || !salaryCoverageStatuses.includes(v.salary_status as SalaryCoverageStatus) || !nullableInt(v.latest_version)
    || !(v.latest_state === null || (typeof v.latest_state === 'string' && states.includes(v.latest_state))) || !nullableInt(v.valid_version) || !nullableString(v.valid_effective_from)) {
    return null;
  }
  return {
    employee_id: v.employee_id, employee_code: v.employee_code, employee_name: v.employee_name, employment_episode_id: v.employment_episode_id,
    joining_date: v.joining_date, last_working_date: v.last_working_date, episode_status: v.episode_status, employment_episode_conflict: v.employment_episode_conflict,
    current_department_id: v.current_department_id, current_department_name: v.current_department_name, salary_status: v.salary_status as SalaryCoverageStatus,
    latest_version: v.latest_version, latest_state: v.latest_state as AssignmentState | null, valid_version: v.valid_version, valid_effective_from: v.valid_effective_from,
  };
}

function parseStatusReport(value: unknown): SalaryStatusReport | null {
  if (!isRecord(value) || !isRecord(value.summary) || !Array.isArray(value.data)) {
    return null;
  }
  const s = value.summary;
  const counts = [s.total, s.valid_assignment, s.no_salary_history, s.history_without_valid_assignment, value.current_page, value.per_page, value.total, value.last_page];
  if (typeof value.as_of !== 'string' || (value.as_of_basis !== 'requested' && value.as_of_basis !== 'company_local_default') || typeof value.population !== 'string'
    || typeof s.scope !== 'string' || counts.some((count) => typeof count !== 'number' || !Number.isInteger(count)) || !nullableInt(value.from) || !nullableInt(value.to)) {
    return null;
  }
  const data: SalaryStatusRow[] = [];
  for (const item of value.data as unknown[]) {
    const row = parseStatusRow(item);
    if (row === null) {
      return null;
    }
    data.push(row);
  }
  return {
    as_of: value.as_of, as_of_basis: value.as_of_basis, population: value.population,
    summary: {
      scope: s.scope, total: s.total as number, valid_assignment: s.valid_assignment as number, no_salary_history: s.no_salary_history as number,
      history_without_valid_assignment: s.history_without_valid_assignment as number,
    },
    data, current_page: value.current_page as number, per_page: value.per_page as number, total: value.total as number, last_page: value.last_page as number,
    from: value.from, to: value.to,
  };
}

function parseValidity(value: unknown): SalaryValidity | null {
  // The endpoint states that it answers assignment validity only and does not check eligibility.
  if (!isRecord(value) || typeof value.employee_id !== 'string' || typeof value.date !== 'string' || value.meaning !== 'assignment_validity_only'
    || value.employment_or_payroll_eligibility_checked !== false) {
    return null;
  }
  if (value.assignment === null) {
    return { employee_id: value.employee_id, date: value.date, assignment: null };
  }
  const assignment = parseAssignment(value.assignment);
  return assignment === null ? null : { employee_id: value.employee_id, date: value.date, assignment };
}
