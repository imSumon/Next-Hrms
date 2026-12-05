import { Suspense, useCallback, useMemo, useState } from 'react';
import { Outlet, useLocation } from 'react-router-dom';
import { AppShellView } from './AppShell';
import { useRouteActiveCompany } from './ActiveCompanyIndicator';
import {
  SessionPageContext,
  type SessionPageMetadata,
} from './SessionPageContext';
import { WorkspaceLoading } from './WorkspaceLoading';

type RegisteredPage = {
  routeKey: string;
  metadata: SessionPageMetadata;
};

export function PersistentSessionLayout() {
  const location = useLocation();

  const navigationIdentity =
    `${location.pathname}`;

  const [navigation, setNavigation] = useState({
    identity: navigationIdentity,
    revision: 0,
  });

  const currentNavigation =
    navigation.identity === navigationIdentity
      ? navigation
      : {
          identity: navigationIdentity,
          revision: navigation.revision + 1,
        };

  if (currentNavigation !== navigation) {
    setNavigation(currentNavigation);
  }

  const routeKey =
    `${currentNavigation.revision}:${currentNavigation.identity}`;

  const company = useRouteActiveCompany(routeKey);

  const [page, setRegisteredPage] =
    useState<RegisteredPage | null>(null);

  const setPage = useCallback(
    (metadata: SessionPageMetadata) => {
      setRegisteredPage((previous) => {
        if (
          previous?.routeKey === routeKey &&
          previous.metadata.title === metadata.title &&
          previous.metadata.extra === metadata.extra &&
          previous.metadata.info === metadata.info
        ) {
          return previous;
        }

        return { routeKey, metadata };
      });
    },
    [routeKey],
  );

  const context = useMemo(() => ({ setPage }), [setPage]);

  const metadata =
    company.status === 'ready' && page?.routeKey === routeKey
      ? page.metadata
      : { title: 'Workspace' };

  return (
    <SessionPageContext.Provider value={context}>
      <AppShellView
        title={metadata.title}
        extra={metadata.extra}
        info={metadata.info}
        company={company}
        persistent
      >
        <Suspense fallback={<WorkspaceLoading />}>
          <Outlet />
        </Suspense>
      </AppShellView>
    </SessionPageContext.Provider>
  );
}