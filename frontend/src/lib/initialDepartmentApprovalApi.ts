/**
 * Step 19B M4-B4H-05C: initial department approval API. Every endpoint needs the
 * signed-in member's active company and the approve_initial_employment_facts
 * grant; the backend decides access. The decision file is sent as its exact
 * original text and the server computes the authoritative SHA-256.
 */

export type ApprovalStatus = 'active' | 'expired' | 'revoked' | 'applied' | 'invalid';

export type ApprovalRow = {
  approval_id: string;
  status: ApprovalStatus;
  cutover_date: string | null;
  artifact_sha256: string | null;
  approver_user_id: string | null;
  approver_name: string | null;
  approver_still_authorized: boolean;
  decisions: number | null;
  planned_creates: number | null;
  approved_at: string | null;
  expires_at: string | null;
  revoked_at: string | null;
  revocation_reason: string | null;
  applied_at: string | null;
};

export type ApprovalList = { company_id: string; data: ApprovalRow[] };

export type PreviewOutcome = 'create' | 'match' | 'excluded' | 'conflict';

export type PreviewRow = {
  employee_source_key: string;
  employee_id: string;
  employee_code: string | null;
  display_name: string | null;
  legacy_department_key: string | null;
  proposed_department_id: string | null;
  proposed_department_name: string | null;
  decision: 'include' | 'exclude' | null;
  requires_hr_confirmation: boolean;
  effective_from: string | null;
  outcome: PreviewOutcome;
  reason: string | null;
};

export type Preview = {
  company_id: string;
  cutover_date: string;
  artifact_sha256: string;
  decisions: number;
  summary: {
    create: number;
    match: number;
    excluded: number;
    conflict: number;
    hr_confirmation_required: number;
    by_reason: Record<string, number>;
  };
  approvable: boolean;
  rows: PreviewRow[];
};

export type RecordedApproval = {
  approval_id: string;
  company_id: string;
  cutover_date: string;
  artifact_sha256: string;
  approver_user_id: string;
  decisions: number;
  planned_creates: number;
  approved_at: string;
  expires_at: string;
};

export type ApiResult<T> =
  | { status: 'ok'; body: T }
  | { status: 'unauthenticated' }
  | { status: 'forbidden'; message: string }
  | { status: 'invalid'; message: string; preview?: Preview }
  | { status: 'error'; message: string }
  | { status: 'aborted' };

/** Backend rule: artifact is a string of at most 200,000 characters. */
export const ARTIFACT_MAX_CHARACTERS = 200_000;

export const approvalMessages = {
  unauthenticated: 'The Laravel session is not authenticated.',
  forbidden: 'Approving initial department mappings is not authorized for this company.',
  error: 'The initial department approvals could not be read.',
  saveError: 'The request could not be completed. Nothing was changed.',
};

const base = '/api/initial-department-approvals';

export function fetchApprovals(signal?: AbortSignal): Promise<ApiResult<ApprovalList>> {
  return request<ApprovalList>('GET', base, undefined, signal);
}

export function previewDecisionFile(artifact: string): Promise<ApiResult<Preview>> {
  return request<Preview>('POST', `${base}/preview`, { artifact });
}

export function approveDecisionFile(artifact: string, expiresAt: string): Promise<ApiResult<RecordedApproval>> {
  return request<RecordedApproval>('POST', base, { artifact, expires_at: expiresAt });
}

export function revokeApproval(approvalId: string, reason: string): Promise<ApiResult<{ approval_id: string; revoked: boolean }>> {
  return request<{ approval_id: string; revoked: boolean }>('POST', `${base}/${encodeURIComponent(approvalId)}/revoke`, { reason });
}

export type DecisionFile = { name: string; text: string; bytes: number };

/**
 * Reads the decision file without changing it: the bytes must be valid UTF-8
 * with no byte-order mark, and the decoded text must re-encode to exactly the
 * same bytes. Nothing is parsed, reformatted or regenerated here.
 */
export async function readDecisionFile(file: File): Promise<{ ok: true; file: DecisionFile } | { ok: false; message: string }> {
  let bytes: Uint8Array;
  try {
    bytes = new Uint8Array(await file.arrayBuffer());
  } catch {
    return { ok: false, message: 'The file could not be read.' };
  }
  if (bytes.length === 0) {
    return { ok: false, message: 'The file is empty.' };
  }
  if (bytes.length >= 3 && bytes[0] === 0xef && bytes[1] === 0xbb && bytes[2] === 0xbf) {
    return { ok: false, message: 'The file starts with a UTF-8 byte-order mark (BOM). Save it as UTF-8 without BOM; the file was not changed.' };
  }
  let text: string;
  try {
    text = new TextDecoder('utf-8', { fatal: true, ignoreBOM: true }).decode(bytes);
  } catch {
    return { ok: false, message: 'The file is not valid UTF-8.' };
  }
  if (text.trim() === '') {
    return { ok: false, message: 'The file is empty.' };
  }
  if ([...text].length > ARTIFACT_MAX_CHARACTERS) {
    return { ok: false, message: `The file is larger than the ${ARTIFACT_MAX_CHARACTERS.toLocaleString()}-character limit.` };
  }
  const reencoded = new TextEncoder().encode(text);
  if (reencoded.length !== bytes.length || reencoded.some((value, index) => value !== bytes[index])) {
    return { ok: false, message: 'The file could not be read without changing it.' };
  }
  return { ok: true, file: { name: file.name, text, bytes: bytes.length } };
}

async function request<T>(method: 'GET' | 'POST', path: string, body?: Record<string, unknown>, signal?: AbortSignal): Promise<ApiResult<T>> {
  const fallback = method === 'GET' ? approvalMessages.error : approvalMessages.saveError;
  let response: Response;
  try {
    response = await fetch(path, {
      method,
      headers: method === 'GET'
        ? { Accept: 'application/json' }
        : { Accept: 'application/json', 'Content-Type': 'application/json', ...xsrfHeader() },
      credentials: 'same-origin',
      body: body === undefined ? undefined : JSON.stringify(body),
      signal,
    });
  } catch (error) {
    if (error instanceof DOMException && error.name === 'AbortError') {
      return { status: 'aborted' };
    }
    return { status: 'error', message: fallback };
  }
  if (response.status === 401) {
    return { status: 'unauthenticated' };
  }
  let json: unknown = null;
  try {
    json = await response.json();
  } catch (error) {
    if (error instanceof DOMException && error.name === 'AbortError') {
      return { status: 'aborted' };
    }
  }
  if (response.status === 403) {
    return { status: 'forbidden', message: messageOf(json) ?? approvalMessages.forbidden };
  }
  if (response.status === 419) {
    return { status: 'error', message: 'The session security token expired. Reload the page and try again.' };
  }
  if (response.status === 422) {
    const preview = isRecord(json) && isRecord(json.preview) ? (json.preview as Preview) : undefined;
    return { status: 'invalid', message: validationText(json) ?? fallback, preview };
  }
  if (!response.ok || json === null) {
    return { status: 'error', message: fallback };
  }
  return { status: 'ok', body: json as T };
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

function messageOf(json: unknown): string | null {
  return isRecord(json) && typeof json.message === 'string' && json.message !== '' ? json.message : null;
}

function validationText(json: unknown): string | null {
  if (isRecord(json) && isRecord(json.errors)) {
    const messages = Object.values(json.errors)
      .flatMap((value) => (Array.isArray(value) ? value : []))
      .filter((message): message is string => typeof message === 'string' && message !== '');
    if (messages.length > 0) {
      return [...new Set(messages)].join(' ');
    }
  }
  return messageOf(json);
}
