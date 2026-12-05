/**
 * M3-B: read-only platform workspace API (Laravel session + server-side platform
 * permission checks on every request). Never sends or selects a company.
 */
export type PlatformMe = {
  name: string;
  tier: string;
  tier_label: string;
  permissions: string[];
  has_company_access: boolean;
};

export type PlatformDashboard = {
  generated_at: string;
  companies?: { total: number; pending?: number; active: number; suspended: number; withdrawn: number; employees: number; active_memberships: number };
  administrators?: { tier: string; label: string; active: number }[];
  recent_audit?: { id: string; action_kind: string; subject_kind: string; source: string; acted_at: string | null }[];
};

export type PlatformCompany = {
  id: string;
  name: string;
  code: string | null;
  status: string;
  employees: number;
  active_memberships: number;
  created_at: string | null;
};

export type PlatformRead<T> =
  | { status: 'ok'; data: T }
  | { status: 'unauthenticated' }
  | { status: 'forbidden' }
  | { status: 'error' };

export const PLATFORM_COMPANIES_VIEW = 'platform.companies.view';

async function readPlatform<T>(path: string, signal?: AbortSignal): Promise<PlatformRead<T>> {
  try {
    const response = await fetch(path, {
      method: 'GET',
      headers: { Accept: 'application/json' },
      credentials: 'same-origin',
      signal,
    });
    if (response.status === 401) {
      return { status: 'unauthenticated' };
    }
    if (response.status === 403) {
      return { status: 'forbidden' };
    }
    if (!response.ok) {
      return { status: 'error' };
    }
    return { status: 'ok', data: (await response.json()) as T };
  } catch {
    return { status: 'error' };
  }
}

export const fetchPlatformMe = (signal?: AbortSignal) => readPlatform<PlatformMe>('/api/platform/me', signal);
export const fetchPlatformDashboard = (signal?: AbortSignal) => readPlatform<PlatformDashboard>('/api/platform/dashboard', signal);
export const fetchPlatformCompanies = (signal?: AbortSignal) =>
  readPlatform<{ companies: PlatformCompany[] }>('/api/platform/companies', signal);

/** Readable label for a platform audit action key (no values or reasons are shown). */
export function platformActionLabel(action: string): string {
  const text = action.replace(/^platform_/, '').replace(/_/g, ' ');
  return text.charAt(0).toUpperCase() + text.slice(1);
}

// ----- M3-C: platform management (CSRF via the XSRF cookie; the server re-checks every permission) -----

export const PLATFORM_PERMISSIONS = {
  securityManage: 'platform.security.manage',
  adminsManage: 'platform.admins.manage',
  companiesView: 'platform.companies.view',
  companiesOnboard: 'platform.companies.onboard',
  companiesActivate: 'platform.companies.activate',
  companiesSuspend: 'platform.companies.suspend',
  auditRead: 'platform.audit.read',
} as const;

export type PlatformWrite<T> = { status: 'ok'; data: T } | { status: 'error'; message: string; code: number };

function xsrfHeader(): Record<string, string> {
  const row = document.cookie.split('; ').find((part) => part.startsWith('XSRF-TOKEN='));
  const token = row ? decodeURIComponent(row.slice('XSRF-TOKEN='.length)) : '';
  return token === '' ? {} : { 'X-XSRF-TOKEN': token };
}

export async function platformPost<T>(path: string, body: Record<string, unknown>): Promise<PlatformWrite<T>> {
  try {
    const response = await fetch(path, {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...xsrfHeader() },
      credentials: 'same-origin',
      body: JSON.stringify(body),
    });
    const value = (await response.json().catch(() => ({}))) as { message?: unknown; errors?: Record<string, unknown> };
    if (response.ok) {
      return { status: 'ok', data: value as T };
    }
    if (response.status === 401) {
      window.location.replace('/login');
    }
    const first = value.errors ? Object.values(value.errors).flat()[0] : undefined;
    const message = typeof first === 'string' ? first : typeof value.message === 'string' ? value.message : 'The request was not completed.';
    return { status: 'error', message, code: response.status };
  } catch {
    return { status: 'error', message: 'The request could not be sent.', code: 0 };
  }
}

export type PlatformMembership = {
  id: string;
  user_id: string;
  name: string;
  email: string;
  status: string;
  can_manage_employees: boolean;
  can_manage_organization_masters: boolean;
  updated_at: string | null;
};

export type PlatformAdministratorRow = {
  id: string;
  name: string;
  email: string;
  tier: string;
  status: string;
  grants: string[];
  delegable: string[];
  appointed_at: string | null;
};

export type PlatformAuditEventRow = {
  id: string;
  acted_at: string | null;
  action_kind: string;
  subject_kind: string;
  subject_id: string;
  company: string | null;
  actor: string;
  source: string;
  reason: string | null;
  previous_value: Record<string, unknown> | null;
  new_value: Record<string, unknown> | null;
};

export type PlatformAuditPage = {
  events: PlatformAuditEventRow[];
  page: number;
  per_page: number;
  total: number;
  filters: { actions: string[]; subjects: string[]; companies: { id: string; name: string }[] };
};

export const fetchCompanyMemberships = (companyId: string, signal?: AbortSignal) =>
  readPlatform<{ company: { id: string; name: string; code: string | null; status: string }; memberships: PlatformMembership[] }>(
    `/api/platform/companies/${encodeURIComponent(companyId)}/memberships`,
    signal,
  );
export const fetchPlatformAdministrators = (signal?: AbortSignal) =>
  readPlatform<{ administrators: PlatformAdministratorRow[]; tiers: string[] }>('/api/platform/administrators', signal);
export const fetchPlatformAudit = (query: URLSearchParams, signal?: AbortSignal) =>
  readPlatform<PlatformAuditPage>(`/api/platform/audit?${query.toString()}`, signal);

export const TIER_LABELS: Record<string, string> = {
  super_admin: 'Super Admin',
  platform_admin: 'Platform Admin',
  platform_hr_admin: 'Platform HR Admin',
};

/** Short label for a permission key, e.g. platform.companies.view -> Companies view. */
export function permissionLabel(key: string): string {
  const text = key.replace(/^platform\./, '').replace(/[._]/g, ' ');
  return text.charAt(0).toUpperCase() + text.slice(1);
}
