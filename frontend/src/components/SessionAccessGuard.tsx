import { useEffect, useState, type ReactNode } from 'react';
import { useLocation } from 'react-router-dom';
import { readCompanyContext } from './ActiveCompanyIndicator';

/**
 * M2 (D-LOCAL-03): protected /session/* pages never render an empty shell for a
 * signed-out session. The first load waits for GET /api/company/context:
 * 401 goes to the sign-in page, 403 (no company selected) to company selection.
 * The check repeats on route change and when the window regains focus, so a
 * logout in another tab also leaves this one. The backend still enforces access.
 */
export function SessionAccessGuard({ children }: { children: ReactNode }) {
  const { pathname } = useLocation();
  const protectedPath = pathname.startsWith('/session/');
  const [checked, setChecked] = useState(false);

  useEffect(() => {
    if (!protectedPath) {
      return;
    }
    let cancelled = false;
    const controller = new AbortController();

    const check = async () => {
      const context = await readCompanyContext(controller.signal);
      if (cancelled) {
        return;
      }
      if (context.status === 'unauthenticated') {
        window.location.replace('/login');
        return;
      }
      if (context.status === 'none') {
        window.location.replace('/company');
        return;
      }
      setChecked(true);
    };
    const onFocus = () => {
      if (document.visibilityState === 'visible') {
        void check();
      }
    };

    void check();
    window.addEventListener('focus', onFocus);
    document.addEventListener('visibilitychange', onFocus);

    return () => {
      cancelled = true;
      controller.abort();
      window.removeEventListener('focus', onFocus);
      document.removeEventListener('visibilitychange', onFocus);
    };
  }, [protectedPath, pathname]);

  if (protectedPath && !checked) {
    return null;
  }

  return <>{children}</>;
}
