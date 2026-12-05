import { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { readCompanyContext } from '../components/ActiveCompanyIndicator';
import { landingPath } from '../lib/appNavigation';
import { navigationAccess } from '../lib/navigationAccess';
import { PRODUCT_NAME } from '../release';

/**
 * UX-NAV-01A: /session, where sign-in and company selection land.
 *
 * Sends the member to the first workspace their own grants open (landingPath);
 * the server still enforces every grant on that page. Without a session it goes
 * to the Laravel sign-in page, and without an active company to the company
 * page; each target is a different route, so no redirect can loop back here.
 */
export function SessionLandingPage() {
  const navigate = useNavigate();
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    document.title = `Signing in · ${PRODUCT_NAME}`;
    const controller = new AbortController();
    void (async () => {
      const context = await readCompanyContext(controller.signal);
      if (controller.signal.aborted) {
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
      if (context.status !== 'ok') {
        setFailed(true);
        return;
      }
      const access = await navigationAccess();
      if (!controller.signal.aborted) {
        navigate(landingPath(access), { replace: true });
      }
    })();
    return () => controller.abort();
  }, [navigate]);

  return (
    <main className="mx-auto max-w-xl px-4 py-16 text-stone-700">
      {failed ? (
        <div role="alert">
          <h1 className="text-xl font-semibold text-stone-900">{PRODUCT_NAME} could not confirm your session.</h1>
          <p className="mt-2 text-sm">
            <a className="font-semibold text-indigo-700" href="/session">Try again</a> or <a className="font-semibold text-indigo-700" href="/login">sign in</a>.
          </p>
        </div>
      ) : (
        <p role="status">Opening {PRODUCT_NAME}…</p>
      )}
    </main>
  );
}
