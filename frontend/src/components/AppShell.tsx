import { useEffect, useLayoutEffect, useMemo, useState, type ReactNode } from 'react';
import { DownOutlined, LogoutOutlined, MenuOutlined, SwapOutlined, UserOutlined } from '@ant-design/icons';
import { App as AntApp, Button, ConfigProvider, Drawer, Dropdown, Grid, Layout, Menu, Space, Typography } from 'antd';
import type { MenuProps } from 'antd';
import { useLocation, useNavigate } from 'react-router-dom';
import { locate, navigationTree } from '../lib/appNavigation';
import { useNavigationAccess } from '../lib/navigationAccess';
import { BRAND_ASSETS, CORPORATE_NAME, PRODUCT_BY, PRODUCT_NAME, PRODUCT_TAGLINE, releaseLabel } from '../release';
import { crystalBlueColors, crystalBlueEffects, hrmsColors, hrmsTheme } from '../theme';
import { ActiveCompanyGuard, ActiveCompanyTag, companyAllowsContent, useActiveCompany, type ActiveCompany } from './ActiveCompanyIndicator';
import { PageHeader } from './PageHeader';
import { WorkspaceLoading } from './WorkspaceLoading';
import { useSessionPageContext } from './SessionPageContext';
import './AppShell.crystal.css';
import { SessionLogoutError, SignedOutScreen, useSessionLogout } from './SessionLogout';

/**
 * UX-02B1: the one application shell for real authenticated React pages.
 *
 * - Branding, release label, active company, company switch and a user menu
 *   with Sign out in one header; the former duplicate top-link bar is gone.
 * - One grouped sidebar (collapsible; a drawer on small screens) built from
 *   existing access checks and real routes only.
 * - Navigation and page content appear only once the active company is
 *   confirmed (PAY-M1c-T2-F2); a signed-out session shows no navigation.
 * - Authentication, CSRF and company isolation are unchanged: the Laravel
 *   session, the XSRF cookie and the server's grant checks still decide access.
 */
type AppShellProps = {
  title: string;
  extra?: ReactNode;
  info?: string;
  children: ReactNode;
};

export function AppShell(props: AppShellProps) {
  const context = useSessionPageContext();

  if (context) {
    return <SessionWorkspace {...props} />;
  }

  return <AppShellFrame {...props} />;
}

function SessionWorkspace({ title, extra, info, children }: AppShellProps) {
  const context = useSessionPageContext();
  const setPage = context?.setPage;

  useLayoutEffect(() => {
    setPage?.({ title, extra, info });
  }, [setPage, title, extra, info]);

  return <>{children}</>;
}

export function AppShellFrame(props: AppShellProps) {
  const company = useActiveCompany();
  return <AppShellView {...props} company={company} />;
}

type AppShellViewProps = AppShellProps & {
  company: ActiveCompany;
  persistent?: boolean;
};

export function AppShellView({
  title,
  extra,
  info,
  children,
  company,
  persistent = false,
}: AppShellViewProps) {
  const logout = useSessionLogout();
  const location = useLocation();
  const navigate = useNavigate();
  const access = useNavigationAccess();
  const desktop = Grid.useBreakpoint().lg !== false;
  const [menuOpen, setMenuOpen] = useState(false);
  const [collapsed, setCollapsed] = useState(false);
  const [expandedKeys, setExpandedKeys] = useState<string[]>([]);
  const [collapsedOpenKeys, setCollapsedOpenKeys] = useState<string[]>([]);

  const tree = useMemo(() => navigationTree(access), [access]);
  const current = locate(tree, location.pathname);
  const navigationAllowed = company.status === 'ready';
  const activeGroupKey = current?.group.key;
  const visibleEmployeeName =
    !persistent || navigationAllowed ? access.employeeName : undefined;

  useEffect(() => {
    if (persistent && navigationAllowed && activeGroupKey) {
      setExpandedKeys((previous) =>
        previous.includes(activeGroupKey)
          ? previous
          : [...previous, activeGroupKey],
      );
    }
  }, [persistent, navigationAllowed, activeGroupKey, location.pathname]);
  const sidebarVisible = navigationAllowed || persistent;
  const workspaceRevalidating =
    persistent && company.status === 'revalidating';
  const contentAllowed = persistent
    ? company.status === 'ready'
    : companyAllowsContent(company);

  useEffect(() => {
    setMenuOpen(false);
  }, [location.pathname, desktop]);

  useEffect(() => {
    document.title = `${title} · ${PRODUCT_NAME}`;
  }, [title]);

  if (logout.state === 'signed_out' || (persistent && company.status === 'unauthenticated')) {
    return <SignedOutScreen />;
  }

  const items: MenuProps['items'] = tree.map((group) =>
    group.key === 'dashboard'
      ? {
          key: group.children[0].key,
          icon: group.children[0].icon,
          label: group.children[0].label,
        }
      : {
          key: group.key,
          icon: group.icon,
          label: group.label,
          children: group.children.map((item) => ({
            key: item.key,
            icon: item.icon,
            label: item.label,
          })),
        },
  );

  const menu = (
    <Menu
      theme="dark"
      mode="inline"
      inlineIndent={16}
      selectedKeys={current ? [current.item.key] : []}
      {...(persistent
        ? {
            openKeys: desktop && collapsed
              ? collapsedOpenKeys
              : expandedKeys,
            onOpenChange: (keys: string[]) => {
              if (desktop && collapsed) {
                setCollapsedOpenKeys(keys);
              } else {
                setExpandedKeys(keys);
              }
            },
          }
        : {
            defaultOpenKeys: current ? [current.group.key] : [],
          })}
      items={items}
      onClick={({ key }) => {
        setMenuOpen(false);
        navigate(key);
      }}
      style={{ background: 'transparent', borderInlineEnd: 'none' }}
      aria-label="Application menu"
    />
  );

  const userItems: MenuProps['items'] = [
    { key: 'who', disabled: true, label: <span className="text-stone-600">{visibleEmployeeName ?? 'Signed-in member'}</span> },
    { type: 'divider' },
    { key: 'company', icon: <SwapOutlined />, label: <a href="/company">Switch company</a> },
    { key: 'logout', icon: <LogoutOutlined />, danger: true, disabled: logout.state === 'pending', label: 'Sign out' },
  ];

  return (
    <ConfigProvider theme={hrmsTheme}>
      <AntApp>
        <div className={`min-h-screen nree-crystal-shell ${persistent ? "nree-persistent-shell" : ""}`} style={{ background: crystalBlueColors.workspaceBackground, color: hrmsColors.text }}>

{/* UX-LAYOUT-01: full-width workspace (no centred maximum width); wide tables scroll inside their own containers. */}
          <Layout className={`w-full min-h-screen bg-transparent ${persistent ? "nree-persistent-layout" : ""}`} style={{ background: 'transparent' }}>
            {desktop && sidebarVisible ? (
              <Layout.Sider
                width={256}
                collapsedWidth={72}
                theme="dark"
                collapsible
                collapsed={collapsed}
                onCollapse={setCollapsed}
                className={`nree-crystal-sidebar ${collapsed ? "nree-sidebar-collapsed" : "nree-sidebar-expanded"}`}
                style={{
                  background: crystalBlueEffects.sidebarGradient,
                  boxShadow: crystalBlueEffects.sidebarEdgeShadow,
                }}
              >
<div className="nree-sidebar-frame">
  <div className="nree-glass-brand">
    <img
      src="/branding/nree-logo.png"
      alt={PRODUCT_NAME}
      className={collapsed ? "nree-glass-logo-small" : "nree-glass-logo"}
    />
  </div>
<div className="nree-sidebar-navigation">
    {navigationAllowed ? menu : null}
  </div>
  {navigationAllowed ? (
    <div className="nree-sidebar-account">
      <Dropdown
                  trigger={['click']}
                  menu={{ items: userItems, onClick: ({ key }) => {
                    if (key === 'logout') {
                      void logout.logout();
                    }
                  }}}
                >
                  <Button aria-label="Account menu">
                    <Space size="small">
                      <UserOutlined />
                      <span className="hidden sm:inline">{visibleEmployeeName ?? 'Account'}</span>
                      <DownOutlined />
                    </Space>
                  </Button>
                </Dropdown>
    </div>
  ) : null}
</div>
              </Layout.Sider>
            ) : null}
            <Layout.Content className="nree-workspace-content min-w-0">
<header className="border-b border-[#c6daee]"
  style={{
    background: crystalBlueEffects.headerGradient,
    boxShadow: crystalBlueEffects.headerShadow,
  }}>
  <div className="flex w-full flex-wrap items-center gap-3 px-5 py-3">
    {!desktop && navigationAllowed ? (
      <Button icon={<MenuOutlined />}
        aria-label="Open application menu"
        aria-expanded={menuOpen}
        aria-controls="app-mobile-menu"
        onClick={() => setMenuOpen(true)} />
    ) : null}
    {!desktop ? (
      <img src={BRAND_ASSETS.productLogo}
        alt={PRODUCT_NAME} className="h-9 w-auto" />
    ) : null}
    <ActiveCompanyTag company={company} />
    <div className="ml-auto flex items-center gap-3">
      <Button disabled title="Search not yet available">Search</Button>
      <Button disabled title="Notifications not yet available">Notifications</Button>
      {!desktop || !sidebarVisible ? (
        <Dropdown
                  trigger={['click']}
                  menu={{ items: userItems, onClick: ({ key }) => {
                    if (key === 'logout') {
                      void logout.logout();
                    }
                  }}}
                >
                  <Button aria-label="Account menu">
                    <Space size="small">
                      <UserOutlined />
                      <span className="hidden sm:inline">{visibleEmployeeName ?? 'Account'}</span>
                      <DownOutlined />
                    </Space>
                  </Button>
                </Dropdown>
      ) : null}
      <img src={BRAND_ASSETS.corporateLogo}
        alt={CORPORATE_NAME} title={PRODUCT_TAGLINE}
        className="h-7 w-auto shrink-0" />
    </div>
  </div>
</header>
              {!desktop && navigationAllowed ? (
                <Drawer
                  title={PRODUCT_NAME}
                  placement="left"
                  width={280}
                  open={menuOpen}
                  onClose={() => setMenuOpen(false)}
                  styles={{
                    body: {
                      padding: 0,
                      background: crystalBlueEffects.sidebarGradient,
                    },
                  }}
                >
                  <div id="app-mobile-menu" className="nree-crystal-mobile-menu">{menu}</div>
                </Drawer>
              ) : null}
              <SessionLogoutError logout={logout} />
              <div className={persistent ? "nree-page-header" : "contents"}>
                <PageHeader title={title} info={info} breadcrumbs={current && (!persistent || navigationAllowed) ? (current.group.key === 'dashboard' ? ['Dashboard'] : current.item.label === title ? [current.group.label] : [current.group.label, current.item.label]) : []} extra={!persistent || navigationAllowed ? extra : undefined} />
              </div>
              <ActiveCompanyGuard company={company} />
              {persistent ? (
                <>
                  {contentAllowed || workspaceRevalidating ? (
                    <div
                      className="min-h-[360px]"
                      hidden={workspaceRevalidating}
                      inert={workspaceRevalidating}
                      aria-hidden={workspaceRevalidating || undefined}
                    >
                      {children}
                    </div>
                  ) : null}
                  {company.status === 'loading' || workspaceRevalidating ? (
                    <WorkspaceLoading />
                  ) : null}
                </>
              ) : contentAllowed ? children : null}
              <footer className="mt-8 flex flex-wrap items-center gap-2 border-t border-stone-200 pt-3">
                <Typography.Text type="secondary" className="text-xs">{PRODUCT_NAME} · {releaseLabel()} · {PRODUCT_BY}</Typography.Text>
                {/* Official Pro-edge corporate logo (dark artwork on a transparent background, so only on light surfaces). */}
                <img src={BRAND_ASSETS.corporateLogo} alt={CORPORATE_NAME} title={PRODUCT_TAGLINE} className="h-6 w-auto" />
              </footer>
            </Layout.Content>
          </Layout>
        </div>
      </AntApp>
    </ConfigProvider>
  );
}