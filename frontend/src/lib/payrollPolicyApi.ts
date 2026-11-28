/**
 * PAY-M2A-UI: Payroll Policy API client for the six existing endpoints
 * (PayrollPolicyController, decision document sections 28.8-28.12).
 * Same-origin session requests; mutations send a JSON body with the
 * X-XSRF-TOKEN header, never query parameters, and are never retried.
 * Only fixed messages or the server's validation messages are shown; raw
 * response bodies and exception details never reach the UI. The backend
 * (manage_payroll_policy in the active company) decides access and every
 * lifecycle rule, including the company-local date.
 */

export type CalculationBasis = 'calendar_days' | 'fixed_30';
export type PolicyState = 'draft' | 'published' | 'withdrawn';

/** Approved HR labels (PAY-M2A-S1-F1); the API values are unchanged. */
export const basisLabels: Record<CalculationBasis, string> = {
  calendar_days: 'Actual Calendar Days',
  fixed_30: 'Fixed 30 Days — Payable Basis',
};

export const basisDescriptions: Record<CalculationBasis, string> = {
  calendar_days: 'Daily rate = monthly salary ÷ days in the month. Every unpaid half day reduces pay by half a daily rate.',
  fixed_30: 'Daily rate = monthly salary ÷ 30 (÷ 28 or 29 in February). Pay = payable days × daily rate, never more than the salary for the days employed.',
};

export type BasisOption = { value: CalculationBasis; defaultForNewDrafts: boolean };

export type PolicyVersion = {
  id: string;
  version_number: number;
  state: PolicyState;
  revision: number;
  effective_from: string | null;
  calculation_basis: CalculationBasis;
  round_net_to_whole_taka: boolean;
  created_by_user_id: string;
  created_at: string | null;
  updated_by_user_id: string;
  updated_at: string | null;
  published_by_user_id: string | null;
  published_at: string | null;
  withdrawn_by_user_id: string | null;
  withdrawn_at: string | null;
  withdrawal_reason: string | null;
};

export type PolicyList = { bases: BasisOption[]; versions: PolicyVersion[] };

/** Only the settings a draft may carry; nothing else is ever sent. */
export type DraftSettings = {
  effective_from?: string | null;
  calculation_basis?: CalculationBasis;
  round_net_to_whole_taka?: boolean;
};

export type PolicyResult<T> =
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

export const policyMessages = {
  unauthenticated: 'Your session has ended. Sign in again to continue.',
  forbidden: 'You do not have access to the Payroll Policy in the active company.',
  notFound: 'This policy version is no longer available in the active company. Refresh the page.',
  conflict: 'This payroll policy changed since you loaded it. Your unsaved values are kept. Refresh to review the latest version before trying again.',
  sessionExpired: 'The page security token has expired. Reload the page and try again.',
  rateLimited: 'Too many requests. Wait a moment and try again.',
  readError: 'The payroll policy could not be loaded. Try again.',
  saveError: 'The change could not be saved. Try again.',
};

const policyPath = '/api/payroll/policies';
const idPattern = /^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/;

export function fetchPolicies(signal?: AbortSignal): Promise<PolicyResult<PolicyList>> {
  return request(policyPath, 'GET', undefined, signal, parseList);
}

export function createDraft(settings: DraftSettings, signal?: AbortSignal): Promise<PolicyResult<PolicyVersion>> {
  return request(policyPath, 'POST', settings, signal, parseVersion);
}

export function updateDraft(id: string, expectedRevision: number, changes: DraftSettings, signal?: AbortSignal): Promise<PolicyResult<PolicyVersion>> {
  return request(versionPath(id), 'PATCH', { expected_revision: expectedRevision, ...changes }, signal, parseVersion);
}

export function publishPolicy(id: string, expectedRevision: number, signal?: AbortSignal): Promise<PolicyResult<PolicyVersion>> {
  return request(`${versionPath(id)}/publish`, 'POST', { expected_revision: expectedRevision }, signal, parseVersion);
}

export function withdrawPolicy(id: string, expectedRevision: number, reason: string, signal?: AbortSignal): Promise<PolicyResult<PolicyVersion>> {
  return request(`${versionPath(id)}/withdraw`, 'POST', { expected_revision: expectedRevision, reason }, signal, parseVersion);
}

function versionPath(id: string): string {
  if (!idPattern.test(id)) {
    // Never builds a path from an unexpected value; the request then fails safely as not found.
    return `${policyPath}/invalid`;
  }
  return `${policyPath}/${id}`;
}

async function request<T>(
  path: string,
  method: 'GET' | 'POST' | 'PATCH',
  body: unknown,
  signal: AbortSignal | undefined,
  parse: (value: unknown) => T | null,
): Promise<PolicyResult<T>> {
  const failure = method === 'GET' ? policyMessages.readError : policyMessages.saveError;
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
      return { status: 'unauthenticated', message: policyMessages.unauthenticated };
    case 403:
      return { status: 'forbidden', message: policyMessages.forbidden };
    case 404:
      return { status: 'not_found', message: policyMessages.notFound };
    case 409:
      return { status: 'conflict', message: policyMessages.conflict };
    case 419:
      return { status: 'session_expired', message: policyMessages.sessionExpired };
    case 422:
      return { status: 'invalid', errors: await validationErrors(response, failure) };
    case 429:
      return { status: 'rate_limited', message: policyMessages.rateLimited };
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

/** Field errors from a 422. The policy API returns only server-defined keys with fixed messages. */
async function validationErrors(response: Response, failure: string): Promise<Record<string, string[]>> {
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
    return Object.keys(errors).length > 0 ? errors : { request: [failure] };
  } catch {
    return { request: [failure] };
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

const bases: CalculationBasis[] = ['calendar_days', 'fixed_30'];
const states: PolicyState[] = ['draft', 'published', 'withdrawn'];

function nullableString(value: unknown): value is string | null {
  return value === null || typeof value === 'string';
}

function isBasis(value: unknown): value is CalculationBasis {
  return typeof value === 'string' && (bases as string[]).includes(value);
}

function parseList(value: unknown): PolicyList | null {
  if (!isRecord(value) || !Array.isArray(value.calculation_bases) || !Array.isArray(value.data)) {
    return null;
  }
  const options: BasisOption[] = [];
  for (const item of value.calculation_bases as unknown[]) {
    if (!isRecord(item) || !isBasis(item.value) || typeof item.default_for_new_drafts !== 'boolean') {
      return null;
    }
    options.push({ value: item.value, defaultForNewDrafts: item.default_for_new_drafts });
  }
  const versions: PolicyVersion[] = [];
  for (const item of value.data as unknown[]) {
    const version = parseVersion(item);
    if (version === null) {
      return null;
    }
    versions.push(version);
  }
  return { bases: options, versions };
}

function parseVersion(value: unknown): PolicyVersion | null {
  if (!isRecord(value)) {
    return null;
  }
  const v = value;
  if (typeof v.id !== 'string' || !idPattern.test(v.id) || typeof v.version_number !== 'number' || typeof v.state !== 'string' || !(states as string[]).includes(v.state)
    || typeof v.revision !== 'number' || !nullableString(v.effective_from) || !isBasis(v.calculation_basis) || typeof v.round_net_to_whole_taka !== 'boolean'
    || typeof v.created_by_user_id !== 'string' || !nullableString(v.created_at) || typeof v.updated_by_user_id !== 'string' || !nullableString(v.updated_at)
    || !nullableString(v.published_by_user_id) || !nullableString(v.published_at) || !nullableString(v.withdrawn_by_user_id) || !nullableString(v.withdrawn_at)
    || !nullableString(v.withdrawal_reason)) {
    return null;
  }
  return {
    id: v.id,
    version_number: v.version_number,
    state: v.state as PolicyState,
    revision: v.revision,
    effective_from: v.effective_from,
    calculation_basis: v.calculation_basis,
    round_net_to_whole_taka: v.round_net_to_whole_taka,
    created_by_user_id: v.created_by_user_id,
    created_at: v.created_at,
    updated_by_user_id: v.updated_by_user_id,
    updated_at: v.updated_at,
    published_by_user_id: v.published_by_user_id,
    published_at: v.published_at,
    withdrawn_by_user_id: v.withdrawn_by_user_id,
    withdrawn_at: v.withdrawn_at,
    withdrawal_reason: v.withdrawal_reason,
  };
}
