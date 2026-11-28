import { useCallback, useEffect, useRef, useState } from 'react';
import { BankOutlined } from '@ant-design/icons';
import { Alert, Button, Tag } from 'antd';
import { fetchEmployeeDirectory } from '../lib/employeeDirectoryApi';

/**
 * PAY-M1c-T2-F2: the active company as the Laravel session enforces it.
 *
 * The company id comes from GET /api/company/context and the display name from the
 * company-scoped employee directory (both resolved by RequireCompanyContext). The name is
 * accepted only when the context is unchanged after it was read, and the context is
 * checked again whenever the window regains focus. No company is ever assumed.
 */
export type ActiveCompany =
  | { status: 'loading' }
  | { status: 'ready'; companyId: string; companyName: string }
  | { status: 'none' }
  | { status: 'unauthenticated' }
  | { status: 'changed' }
  | { status: 'error' };

type ContextRead = { status: 'ok'; companyId: string } | { status: 'none' } | { status: 'unauthenticated' } | { status: 'error' };

async function readCompanyContext(signal?: AbortSignal): Promise<ContextRead> {
  try {
    const response = await fetch('/api/company/context', {
      method: 'GET',
      headers: { Accept: 'application/json' },
      credentials: 'same-origin',
      signal,
    });
    if (response.status === 401) {
      return { status: 'unauthenticated' };
    }
    if (response.status === 403) {
      return { status: 'none' };
    }
    if (!response.ok) {
      return { status: 'error' };
    }
    const value: unknown = await response.json();
    const companyId = typeof value === 'object' && value !== null ? (value as { company_id?: unknown }).company_id : undefined;
    return typeof companyId === 'string' && companyId !== '' ? { status: 'ok', companyId } : { status: 'error' };
  } catch {
    return { status: 'error' };
  }
}

export function useActiveCompany(): ActiveCompany {
  const [state, setState] = useState<ActiveCompany>({ status: 'loading' });
  const loadedId = useRef<string | null>(null);

  const load = useCallback(async (signal?: AbortSignal) => {
    const first = await readCompanyContext(signal);
    if (signal?.aborted) {
      return;
    }
    if (first.status !== 'ok') {
      setState({ status: first.status });
      return;
    }
    const directory = await fetchEmployeeDirectory('', 1, signal);
    if (directory.status === 'aborted' || signal?.aborted) {
      return;
    }
    const second = await readCompanyContext(signal);
    if (signal?.aborted) {
      return;
    }
    if (directory.status !== 'ok' || second.status !== 'ok' || second.companyId !== first.companyId) {
      // The company changed (or could not be confirmed) while the name was read: never show it.
      setState({ status: second.status === 'ok' && second.companyId !== first.companyId ? 'changed' : 'error' });
      return;
    }
    loadedId.current = first.companyId;
    setState({ status: 'ready', companyId: first.companyId, companyName: directory.page.company_name });
  }, []);

  useEffect(() => {
    const controller = new AbortController();
    void load(controller.signal);

    // A switch in another window must not leave this page showing the previous company.
    const recheck = async () => {
      if (document.visibilityState !== 'visible' || loadedId.current === null) {
        return;
      }
      const current = await readCompanyContext();
      if (current.status === 'ok' && current.companyId === loadedId.current) {
        return;
      }
      loadedId.current = null;
      setState(current.status === 'ok' ? { status: 'changed' } : { status: current.status });
    };
    window.addEventListener('focus', recheck);
    document.addEventListener('visibilitychange', recheck);

    return () => {
      controller.abort();
      window.removeEventListener('focus', recheck);
      document.removeEventListener('visibilitychange', recheck);
    };
  }, [load]);

  return state;
}

export function ActiveCompanyTag({ company }: { company: ActiveCompany }) {
  switch (company.status) {
    case 'ready':
      return (
        <Tag icon={<BankOutlined />} color="blue" className="m-0 px-2 py-1 text-sm" data-testid="active-company">
          Active company: <strong>{company.companyName}</strong>
        </Tag>
      );
    case 'loading':
      return <Tag icon={<BankOutlined />} className="m-0" data-testid="active-company">Active company: loading</Tag>;
    case 'none':
      return <Tag icon={<BankOutlined />} color="warning" className="m-0" data-testid="active-company">No company selected</Tag>;
    case 'changed':
      return <Tag icon={<BankOutlined />} color="warning" className="m-0" data-testid="active-company">Company changed</Tag>;
    case 'unauthenticated':
      return null;
    default:
      return <Tag icon={<BankOutlined />} color="error" className="m-0" data-testid="active-company">Company unavailable</Tag>;
  }
}

/**
 * Replaces the page content while the company cannot be confirmed, so data loaded for a
 * previous or unknown company is never shown under the current label.
 */
export function ActiveCompanyGuard({ company }: { company: ActiveCompany }) {
  if (company.status === 'changed') {
    return (
      <Alert
        type="warning"
        showIcon
        message="The active company was changed in another window."
        description="This page was showing data for the previous company. Reload to continue with the current company."
        action={<Button onClick={() => window.location.reload()}>Reload</Button>}
      />
    );
  }
  if (company.status === 'none') {
    return (
      <Alert
        type="info"
        showIcon
        message="Select a company to continue."
        description="This account belongs to more than one company and none is selected for this session."
        action={<Button href="/company">Choose company</Button>}
      />
    );
  }
  if (company.status === 'error') {
    return (
      <Alert
        type="error"
        showIcon
        message="The active company could not be confirmed."
        description="Reload the page or choose the company again."
        action={<Button href="/company">Choose company</Button>}
      />
    );
  }
  return null;
}

/** Page content may be shown only for a confirmed company (or while signed-out handling takes over). */
export function companyAllowsContent(company: ActiveCompany): boolean {
  return company.status === 'ready' || company.status === 'unauthenticated';
}
