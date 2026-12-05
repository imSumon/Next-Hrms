import { useCallback, useEffect, useRef, useState } from 'react';
import { BankOutlined, SwapOutlined } from '@ant-design/icons';
import { Alert, Button, Tag } from 'antd';

/**
 * PAY-M1c-T2-F2: the active company as the Laravel session enforces it.
 *
 * The company id and display name both come from one GET /api/company/context answer
 * (resolved by RequireCompanyContext; UX-NAV-01B: no longer from the employee directory,
 * which self-service members may not read). The context is checked again whenever the
 * window regains focus. No company is ever assumed.
 */
export type ActiveCompany =
  | { status: 'loading' }
  | { status: 'revalidating' }
  | { status: 'ready'; companyId: string; companyName: string; canSwitch?: boolean }
  | { status: 'none' }
  | { status: 'unauthenticated' }
  | { status: 'changed' }
  | { status: 'error' };

export type ContextRead = { status: 'ok'; companyId: string; companyName: string; canSwitch: boolean } | { status: 'none' } | { status: 'unauthenticated' } | { status: 'error' };

export async function readCompanyContext(signal?: AbortSignal): Promise<ContextRead> {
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
    const body = typeof value === 'object' && value !== null ? (value as { company_id?: unknown; company_name?: unknown; can_switch_company?: unknown }) : {};
    return typeof body.company_id === 'string' && body.company_id !== '' && typeof body.company_name === 'string'
      ? { status: 'ok', companyId: body.company_id, companyName: body.company_name, canSwitch: body.can_switch_company === true }
      : { status: 'error' };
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
    loadedId.current = first.companyId;
    setState({ status: 'ready', companyId: first.companyId, companyName: first.companyName, canSwitch: first.canSwitch });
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

/**
 * Route-aware company verification for the persistent session shell.
 * Legacy pages continue using useActiveCompany unchanged.
 */
export function useRouteActiveCompany(routeKey: string): ActiveCompany {
  const [verified, setVerified] = useState<{
    routeKey: string;
    company: ActiveCompany;
  } | null>(null);

  const confirmedId = useRef<string | null>(null);
  const terminalState = useRef<ActiveCompany | null>(null);

  useEffect(() => {
    let active = true;
    let controller: AbortController | null = null;
    let requestId = 0;

    const verify = async () => {
      if (!active || terminalState.current) {
        return;
      }

      controller?.abort();
      const request = new AbortController();
      controller = request;
      const id = ++requestId;

      setVerified((previous) => {
        if (
          previous?.routeKey === routeKey &&
          (previous.company.status === 'ready' ||
            previous.company.status === 'revalidating')
        ) {
          return {
            routeKey,
            company: { status: 'revalidating' },
          };
        }
        return null;
      });

      const result = await readCompanyContext(request.signal);

      if (!active || request.signal.aborted || id !== requestId) {
        return;
      }

      let company: ActiveCompany;

      if (result.status !== 'ok') {
        company = { status: result.status };
        terminalState.current = company;
      } else if (
        confirmedId.current !== null &&
        confirmedId.current !== result.companyId
      ) {
        company = { status: 'changed' };
        terminalState.current = company;
      } else {
        confirmedId.current = result.companyId;
        company = {
          status: 'ready',
          companyId: result.companyId,
          companyName: result.companyName,
          canSwitch: result.canSwitch,
        };
      }

      setVerified({ routeKey, company });
    };

    const recheck = () => {
      if (document.visibilityState === 'visible') {
        void verify();
      }
    };

    void verify();

    window.addEventListener('focus', recheck);
    document.addEventListener('visibilitychange', recheck);

    return () => {
      active = false;
      controller?.abort();
      window.removeEventListener('focus', recheck);
      document.removeEventListener('visibilitychange', recheck);
    };
  }, [routeKey]);

  if (terminalState.current) {
    return terminalState.current;
  }

  return verified?.routeKey === routeKey
    ? verified.company
    : { status: 'loading' };
}

export function ActiveCompanyTag({ company }: { company: ActiveCompany }) {
  switch (company.status) {
    case 'ready':
      return (
        <span className="inline-flex items-center gap-2">
          <Tag icon={<BankOutlined />} color="blue" className="m-0 px-2 py-1 text-sm" data-testid="active-company">
            Active company: <strong>{company.companyName}</strong>
          </Tag>
          {company.canSwitch ? (
            // M2: the server-rendered company selection page lists only authorized companies.
            <Button size="small" icon={<SwapOutlined />} href="/company" data-testid="switch-company">
              Switch company
            </Button>
          ) : null}
        </span>
      );
    case 'revalidating':
      return <Tag icon={<BankOutlined />} className="m-0" data-testid="active-company">Verifying company...</Tag>;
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
        description="No company is selected for this session. Choose one of your authorized companies."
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
