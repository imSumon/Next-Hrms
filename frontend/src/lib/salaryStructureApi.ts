/**
 * PAY-M1c-1: Salary Setup API client for the seven existing salary-structure
 * endpoints (subcategories and salary heads). Same-origin session requests;
 * mutations send JSON with the X-XSRF-TOKEN header, never query parameters,
 * and are never retried. Only fixed or server-approved messages are shown:
 * raw response bodies, HTML error pages and exception details never reach the UI.
 * The backend (manage_salary_structure in the active company) decides access.
 */

export type MainCategory = 'earning' | 'deduction';
export type PayrollUsage = 'recurring_salary' | 'approved_flat_input' | 'classification_only';
export type Calculation = 'fixed_monthly' | 'prorated_by_payable_days';

export type Subcategory = {
  id: string;
  kind: MainCategory;
  code: string;
  name: string;
  display_order: number;
  active: boolean;
  deactivated_at: string | null;
};

export type PurposeDefinition = {
  purpose: string;
  kind: MainCategory;
  payroll_usage: PayrollUsage;
};

export type SalaryHead = {
  id: string;
  subcategory_id: string | null;
  subcategory_code: string | null;
  code: string;
  name: string;
  kind: MainCategory;
  purpose: string;
  payroll_usage: PayrollUsage;
  calculation: Calculation;
  display_order: number;
  active: boolean;
  deactivated_at: string | null;
};

export type SalaryHeadList = { purposes: PurposeDefinition[]; heads: SalaryHead[] };

export type NewSubcategory = { kind: MainCategory; code: string; name: string; display_order: number };
export type NewSalaryHead = { subcategory_id: string; code: string; name: string; purpose: string; calculation: Calculation; display_order: number };
export type SalaryHeadCorrection = { name: string; display_order: number };
/** PAY-M1c-3A: either or both fields; nothing else is ever sent. */
export type SubcategoryCorrection = { name?: string; display_order?: number };

export type SalaryResult<T> =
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

export const salaryMessages = {
  unauthenticated: 'Your session has ended. Sign in again to continue.',
  forbidden: 'You do not have access to Salary Setup in the active company.',
  notFound: 'This record is no longer available. Refresh the list.',
  conflict: 'The salary setup changed while you were working. Refresh and try again.',
  sessionExpired: 'The page security token has expired. Reload the page and try again.',
  rateLimited: 'Too many requests. Wait a moment and try again.',
  readError: 'The salary setup could not be loaded. Try again.',
  saveError: 'The change could not be saved. Try again.',
};

export const mainCategoryLabels: Record<MainCategory, string> = { earning: 'Earnings', deduction: 'Deductions' };

export const payrollUsageLabels: Record<PayrollUsage, string> = {
  recurring_salary: 'Recurring salary',
  approved_flat_input: 'Approved flat input',
  classification_only: 'Classification only',
};

export const calculationLabels: Record<Calculation, string> = {
  fixed_monthly: 'Fixed monthly',
  prorated_by_payable_days: 'Prorated by payable days',
};

const purposeLabelMap: Record<string, string> = {
  fixed_pay: 'Fixed pay',
  allowance: 'Allowance',
  other_earning: 'Other earning',
  fixed_deduction: 'Fixed deduction',
  overtime: 'Overtime',
  bonus: 'Bonus',
  loan_recovery: 'Loan recovery',
  statutory_deduction: 'Statutory deduction',
};

export function purposeLabel(purpose: string): string {
  return purposeLabelMap[purpose] ?? purpose;
}

/** The backend allows proration only for recurring-salary earnings; every other purpose is fixed monthly. */
export function allowedCalculations(definition: PurposeDefinition | undefined): Calculation[] {
  if (definition && definition.kind === 'earning' && definition.payroll_usage === 'recurring_salary') {
    return ['fixed_monthly', 'prorated_by_payable_days'];
  }
  return ['fixed_monthly'];
}

/** Same rule as the backend: a capital letter, then capital letters, digits or underscores (2-30 characters). */
export const codePattern = /^[A-Z][A-Z0-9_]{1,29}$/;

export function fetchSubcategories(signal?: AbortSignal): Promise<SalaryResult<Subcategory[]>> {
  return request('/api/payroll/subcategories', 'GET', undefined, signal, (body) => listOf(body, 'data', parseSubcategory));
}

export function createSubcategory(input: NewSubcategory): Promise<SalaryResult<Subcategory>> {
  return request('/api/payroll/subcategories', 'POST', input, undefined, parseSubcategory);
}

/** PAY-M1c-3A: audited name or display-order correction; an inactive subcategory stays inactive. */
export function correctSubcategory(id: string, input: SubcategoryCorrection): Promise<SalaryResult<Subcategory>> {
  const body: SubcategoryCorrection = {};
  if (input.name !== undefined) {
    body.name = input.name;
  }
  if (input.display_order !== undefined) {
    body.display_order = input.display_order;
  }
  return request(`/api/payroll/subcategories/${encodeURIComponent(id)}`, 'PATCH', body, undefined, parseSubcategory);
}

export function deactivateSubcategory(id: string, reason: string): Promise<SalaryResult<Subcategory>> {
  return request(`/api/payroll/subcategories/${encodeURIComponent(id)}/deactivate`, 'POST', { reason }, undefined, parseSubcategory);
}

export function fetchSalaryHeads(signal?: AbortSignal): Promise<SalaryResult<SalaryHeadList>> {
  return request('/api/payroll/components', 'GET', undefined, signal, (body) => {
    const heads = listOf(body, 'data', parseHead);
    const purposes = listOf(body, 'purposes', parsePurpose);
    return heads && purposes ? { heads, purposes } : null;
  });
}

export function createSalaryHead(input: NewSalaryHead): Promise<SalaryResult<SalaryHead>> {
  return request('/api/payroll/components', 'POST', input, undefined, parseHead);
}

export function correctSalaryHead(id: string, input: SalaryHeadCorrection): Promise<SalaryResult<SalaryHead>> {
  return request(`/api/payroll/components/${encodeURIComponent(id)}`, 'PATCH', input, undefined, parseHead);
}

export function deactivateSalaryHead(id: string, reason: string): Promise<SalaryResult<SalaryHead>> {
  return request(`/api/payroll/components/${encodeURIComponent(id)}/deactivate`, 'POST', { reason }, undefined, parseHead);
}

async function request<T>(
  path: string,
  method: 'GET' | 'POST' | 'PATCH',
  body: unknown,
  signal: AbortSignal | undefined,
  parse: (value: unknown) => T | null,
): Promise<SalaryResult<T>> {
  const failure = method === 'GET' ? salaryMessages.readError : salaryMessages.saveError;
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
      return { status: 'unauthenticated', message: salaryMessages.unauthenticated };
    case 403:
      return { status: 'forbidden', message: salaryMessages.forbidden };
    case 404:
      return { status: 'not_found', message: salaryMessages.notFound };
    case 409:
      return { status: 'conflict', message: salaryMessages.conflict };
    case 419:
      return { status: 'session_expired', message: salaryMessages.sessionExpired };
    case 422:
      return { status: 'invalid', errors: await validationErrors(response) };
    case 429:
      return { status: 'rate_limited', message: salaryMessages.rateLimited };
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
    return Object.keys(errors).length > 0 ? errors : { request: [salaryMessages.saveError] };
  } catch {
    return { request: [salaryMessages.saveError] };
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

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function listOf<T>(body: unknown, key: string, parse: (value: unknown) => T | null): T[] | null {
  if (!isRecord(body) || !Array.isArray(body[key])) {
    return null;
  }
  const rows: T[] = [];
  for (const item of body[key] as unknown[]) {
    const row = parse(item);
    if (row === null) {
      return null;
    }
    rows.push(row);
  }
  return rows;
}

const kinds = ['earning', 'deduction'];
const usages = ['recurring_salary', 'approved_flat_input', 'classification_only'];
const calculations = ['fixed_monthly', 'prorated_by_payable_days'];

function nullableString(value: unknown): value is string | null {
  return value === null || typeof value === 'string';
}

function parseSubcategory(value: unknown): Subcategory | null {
  if (!isRecord(value)) {
    return null;
  }
  const { id, kind, code, name, display_order, active, deactivated_at } = value;
  if (typeof id !== 'string' || typeof kind !== 'string' || !kinds.includes(kind) || typeof code !== 'string' || typeof name !== 'string'
    || typeof display_order !== 'number' || typeof active !== 'boolean' || !nullableString(deactivated_at)) {
    return null;
  }
  return { id, kind: kind as MainCategory, code, name, display_order, active, deactivated_at };
}

function parsePurpose(value: unknown): PurposeDefinition | null {
  if (!isRecord(value)) {
    return null;
  }
  const { purpose, kind, payroll_usage } = value;
  if (typeof purpose !== 'string' || typeof kind !== 'string' || !kinds.includes(kind) || typeof payroll_usage !== 'string' || !usages.includes(payroll_usage)) {
    return null;
  }
  return { purpose, kind: kind as MainCategory, payroll_usage: payroll_usage as PayrollUsage };
}

function parseHead(value: unknown): SalaryHead | null {
  if (!isRecord(value)) {
    return null;
  }
  const { id, subcategory_id, subcategory_code, code, name, kind, purpose, payroll_usage, calculation, display_order, active, deactivated_at } = value;
  if (typeof id !== 'string' || !nullableString(subcategory_id) || !nullableString(subcategory_code) || typeof code !== 'string' || typeof name !== 'string'
    || typeof kind !== 'string' || !kinds.includes(kind) || typeof purpose !== 'string' || typeof payroll_usage !== 'string' || !usages.includes(payroll_usage)
    || typeof calculation !== 'string' || !calculations.includes(calculation) || typeof display_order !== 'number' || typeof active !== 'boolean'
    || !nullableString(deactivated_at)) {
    return null;
  }
  return {
    id, subcategory_id, subcategory_code, code, name, kind: kind as MainCategory, purpose,
    payroll_usage: payroll_usage as PayrollUsage, calculation: calculation as Calculation, display_order, active, deactivated_at,
  };
}
