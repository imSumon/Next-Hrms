import { CompactInfo } from './CompactInfo';
import { createContext, useContext, useEffect, useState, type ReactNode } from 'react';
import { AuditOutlined, BankOutlined, DashboardOutlined, TeamOutlined, DownOutlined, LogoutOutlined, MenuOutlined, SafetyCertificateOutlined, SwapOutlined, UserOutlined } from '@ant-design/icons';
import { App as AntApp, Button, ConfigProvider, Drawer, Dropdown, Grid, Layout, Menu, Space, Tag, Typography } from 'antd';
import type { MenuProps } from 'antd';
import { useLocation, useNavigate } from 'react-router-dom';
import { BRAND_ASSETS, CORPORATE_NAME, PRODUCT_BY, PRODUCT_NAME, PRODUCT_TAGLINE, releaseLabel } from '../release';
import { crystalBlueColors, crystalBlueEffects, hrmsColors, hrmsTheme } from '../theme';
import { fetchPlatformMe, PLATFORM_COMPANIES_VIEW, type PlatformMe } from '../lib/platformApi';
import { PageHeader } from './PageHeader';
import { WorkspaceLoading } from './WorkspaceLoading';
import { SessionLogoutError, SignedOutScreen, useSessionLogout } from './SessionLogout';
import './AppShell.crystal.css';

/**
 * M3-B: the platform workspace in the existing Crystal Blue shell (same sidebar, logo
 * holder, header and footer classes as AppShell; no new design).
 *
 * - Shown only to an active platform administrator: GET /api/platform/me is checked on
 *   load, on route change and when the window regains focus. 401 goes to sign-in,
 *   403 (not a platform administrator) to company selection.
 * - Navigation is built from the caller's current platform permissions only.
 * - No company is selected or implied. "Company workspace" appears only for an account
 *   that also holds an explicit company membership (D-PLAT-02).
 */
const PLATFORM_CONTEXT_HELP = 'Platform oversight only. Company HR data and actions need an explicit company membership.';

const PlatformMeContext = createContext<PlatformMe | null>(null);

export function usePlatformMe(): PlatformMe | null {
  return useContext(PlatformMeContext);
}

type NavItem = { key: string; label: string; icon: ReactNode; permission?: string };

const NAVIGATION: NavItem[] = [
  { key: '/platform', label: 'Platform dashboard', icon: <DashboardOutlined /> },
  { key: '/platform/companies', label: 'Companies', icon: <BankOutlined />, permission: PLATFORM_COMPANIES_VIEW },
  { key: '/platform/administrators', label: 'Administrators', icon: <TeamOutlined />, permission: 'platform.admins.manage' },
  { key: '/platform/audit', label: 'Platform audit', icon: <AuditOutlined />, permission: 'platform.audit.read' },
];

/**
 * UI-CONTEXT-01: compact contextual help beside the role indicator. Opens on hover,
 * keyboard focus or click (click pins it until focus leaves or Escape); one explicit
 * open state, so the three triggers never cancel each other.
 */
function PlatformContextInfo({ tierLabel }: { tierLabel: string }) {
  return (
    <CompactInfo label="About the platform workspace" title={`Signed in as ${tierLabel}`} testId="platform-context-info">
      {PLATFORM_CONTEXT_HELP}
    </CompactInfo>
  );
}

export function platformNavigation(permissions: string[]): NavItem[] {
  return NAVIGATION.filter((item) => item.permission === undefined || permissions.includes(item.permission));
}

export function PlatformShell({ title, children }: { title: string; children: ReactNode }) {
  const logout = useSessionLogout();
  const location = useLocation();
  const navigate = useNavigate();
  const desktop = Grid.useBreakpoint().lg !== false;
  const [collapsed, setCollapsed] = useState(false);
  const [menuOpen, setMenuOpen] = useState(false);
  const [me, setMe] = useState<PlatformMe | null>(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    let cancelled = false;
    const controller = new AbortController();
    const check = async () => {
      const result = await fetchPlatformMe(controller.signal);
      if (cancelled) {
        return;
      }
      if (result.status === 'unauthenticated') {
        window.location.replace('/login');
        return;
      }
      if (result.status === 'forbidden') {
        window.location.replace('/company');
        return;
      }
      if (result.status === 'error') {
        setFailed(true);
        return;
      }
      setFailed(false);
      setMe(result.data);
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
  }, [location.pathname]);

  useEffect(() => {
    document.title = `${title} · ${PRODUCT_NAME}`;
  }, [title]);

  useEffect(() => {
    setMenuOpen(false);
  }, [location.pathname, desktop]);

  if (logout.state === 'signed_out') {
    return <SignedOutScreen />;
  }

  const items = me ? platformNavigation(me.permissions) : [];
  // M3-C: nested pages (e.g. /platform/companies/:id/access) belong to their menu section.
  const current = items
    .filter((item) => location.pathname === item.key || (item.key !== '/platform' && location.pathname.startsWith(`${item.key}/`)))
    .sort((a, b) => b.key.length - a.key.length)[0];
  // A page the caller may not open is never rendered (the API refuses it as well).
  const pageAllowed = me !== null && (location.pathname === '/platform' || current !== undefined);

  const menu = (
    <Menu
      theme="dark"
      mode="inline"
      inlineIndent={16}
      selectedKeys={current ? [current.key] : []}
      items={items.map((item) => ({ key: item.key, icon: item.icon, label: item.label }))}
      onClick={({ key }) => {
        setMenuOpen(false);
        navigate(key);
      }}
      style={{ background: 'transparent', borderInlineEnd: 'none' }}
      aria-label="Platform menu"
    />
  );

  const userItems: MenuProps['items'] = [
    { key: 'who', disabled: true, label: <span className="text-stone-600">{me ? `${me.name} · ${me.tier_label}` : 'Platform account'}</span> },
    { type: 'divider' },
    ...(me?.has_company_access ? [{ key: 'company', icon: <SwapOutlined />, label: <a href="/company">Company workspace</a> }] : []),
    { key: 'logout', icon: <LogoutOutlined />, danger: true, disabled: logout.state === 'pending', label: 'Sign out' },
  ];

  const account = (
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
          <span className="hidden sm:inline">{me?.name ?? 'Account'}</span>
          <DownOutlined />
        </Space>
      </Button>
    </Dropdown>
  );

  return (
    <ConfigProvider theme={hrmsTheme}>
      <AntApp>
        <div className="min-h-screen nree-crystal-shell" style={{ background: crystalBlueColors.workspaceBackground, color: hrmsColors.text }}>
          <Layout className="w-full min-h-screen bg-transparent" style={{ background: 'transparent' }}>
            {desktop && me ? (
              <Layout.Sider
                width={256}
                collapsedWidth={72}
                theme="dark"
                collapsible
                collapsed={collapsed}
                onCollapse={setCollapsed}
                className={`nree-crystal-sidebar ${collapsed ? 'nree-sidebar-collapsed' : 'nree-sidebar-expanded'}`}
                style={{ background: crystalBlueEffects.sidebarGradient, boxShadow: crystalBlueEffects.sidebarEdgeShadow }}
              >
                <div className="nree-sidebar-frame">
                  <div className="nree-glass-brand">
                    <img src="/branding/nree-logo.png" alt={PRODUCT_NAME} className={collapsed ? 'nree-glass-logo-small' : 'nree-glass-logo'} />
                  </div>
                  <div className="nree-sidebar-navigation">{menu}</div>
                  <div className="nree-sidebar-account">{account}</div>
                </div>
              </Layout.Sider>
            ) : null}
            <Layout.Content className="nree-workspace-content min-w-0">
              <header className="border-b border-[#c6daee]" style={{ background: crystalBlueEffects.headerGradient, boxShadow: crystalBlueEffects.headerShadow }}>
                <div className="flex w-full flex-wrap items-center gap-3 px-5 py-3">
                  {!desktop && me ? (
                    <Button icon={<MenuOutlined />} aria-label="Open platform menu" aria-expanded={menuOpen} aria-controls="platform-mobile-menu" onClick={() => setMenuOpen(true)} />
                  ) : null}
                  {!desktop ? <img src={BRAND_ASSETS.productLogo} alt={PRODUCT_NAME} className="h-9 w-auto" /> : null}
                  {me ? (
                    <span className="inline-flex items-center gap-1">
                      <Tag icon={<SafetyCertificateOutlined />} color="blue" className="m-0 px-2 py-1 text-sm" data-testid="platform-workspace">
                        Platform workspace: <strong>{me.tier_label}</strong>
                      </Tag>
                      {/* UI-CONTEXT-01: routine context as a compact indicator (hover, keyboard focus or click). */}
                      <PlatformContextInfo tierLabel={me.tier_label} />
                    </span>
                  ) : (
                    <Tag icon={<SafetyCertificateOutlined />} className="m-0">Platform workspace: verifying</Tag>
                  )}
                  <div className="ml-auto flex items-center gap-3">
                    {!desktop && me ? account : null}
                    <img src={BRAND_ASSETS.corporateLogo} alt={CORPORATE_NAME} title={PRODUCT_TAGLINE} className="h-7 w-auto shrink-0" />
                  </div>
                </div>
              </header>
              {!desktop && me ? (
                <Drawer
                  title={PRODUCT_NAME}
                  placement="left"
                  width={280}
                  open={menuOpen}
                  onClose={() => setMenuOpen(false)}
                  styles={{ body: { padding: 0, background: crystalBlueEffects.sidebarGradient } }}
                >
                  <div id="platform-mobile-menu" className="nree-crystal-mobile-menu">{menu}</div>
                </Drawer>
              ) : null}
              <SessionLogoutError logout={logout} />
              <PageHeader title={title} breadcrumbs={me ? ['Platform'] : []} />
              {failed && me === null ? (
                <Typography.Paragraph type="danger" role="alert">The platform workspace could not be loaded. Reload the page to try again.</Typography.Paragraph>
              ) : null}
              {me === null && !failed ? <WorkspaceLoading /> : null}
              {pageAllowed ? <PlatformMeContext.Provider value={me}>{children}</PlatformMeContext.Provider> : null}
              {me !== null && !pageAllowed ? (
                <Typography.Paragraph type="secondary" role="status">This platform page is not available for your account.</Typography.Paragraph>
              ) : null}
              <footer className="mt-8 flex flex-wrap items-center gap-2 border-t border-stone-200 pt-3">
                <Typography.Text type="secondary" className="text-xs">{PRODUCT_NAME} · {releaseLabel()} · {PRODUCT_BY}</Typography.Text>
                <img src={BRAND_ASSETS.corporateLogo} alt={CORPORATE_NAME} title={PRODUCT_TAGLINE} className="h-6 w-auto" />
              </footer>
            </Layout.Content>
          </Layout>
        </div>
      </AntApp>
    </ConfigProvider>
  );
}
