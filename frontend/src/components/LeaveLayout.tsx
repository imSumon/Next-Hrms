import { useEffect, useState, type ReactNode } from 'react';
import { AuditOutlined, CheckSquareOutlined, FileTextOutlined, MenuOutlined, SolutionOutlined, TeamOutlined, UserOutlined } from '@ant-design/icons';
import { Alert, App as AntApp, Button, ConfigProvider, Drawer, Grid, Layout, Menu } from 'antd';
import { useLocation, useNavigate } from 'react-router-dom';
import { fetchLeaveAccess, type LeaveAccess } from '../lib/leaveApi';
import { resultMessage, type RosterResult } from '../lib/rosterApi';
import { hrmsColors, hrmsTheme } from '../theme';
import { RealSessionLinks } from './RealSessionLinks';
import { SessionLogoutButton, SessionLogoutError, SignedOutScreen, useSessionLogout } from './SessionLogout';

/**
 * Leave workspace inside the existing session shell. Menu entries follow the
 * signed-in user's own leave grants in the active company; the server still
 * enforces every grant.
 */
export function LeaveLayout({ title, children }: { title: string; children: (access: LeaveAccess) => ReactNode }) {
  const logout = useSessionLogout();
  const location = useLocation();
  const navigate = useNavigate();
  const [access, setAccess] = useState<RosterResult<LeaveAccess> | null>(null);
  // Below lg the menu opens in a drawer instead of a sidebar that squeezes the page.
  const desktop = Grid.useBreakpoint().lg !== false;
  const [menuOpen, setMenuOpen] = useState(false);

  useEffect(() => {
    setMenuOpen(false);
  }, [location.pathname, desktop]);

  useEffect(() => {
    const controller = new AbortController();
    fetchLeaveAccess(controller.signal).then((result) => {
      if (result.status !== 'aborted') {
        setAccess(result);
      }
    });
    return () => controller.abort();
  }, []);

  if (logout.state === 'signed_out') {
    return <SignedOutScreen />;
  }

  const grants = access?.status === 'ok' ? access.body : null;
  const items = grants === null ? [] : [
    ...(grants.employee ? [{ key: '/session/leave', icon: <UserOutlined />, label: 'My Leave' }] : []),
    ...(grants.approver_levels.length > 0 ? [{ key: '/session/leave/approvals', icon: <CheckSquareOutlined />, label: 'Leave Approvals' }] : []),
    ...(grants.writer || grants.confirmer || grants.submitter || grants.cancellation_reviewer ? [{ key: '/session/leave/hr', icon: <TeamOutlined />, label: 'HR Leave' }] : []),
    ...(grants.writer ? [
      { key: '/session/leave-types', icon: <FileTextOutlined />, label: 'Leave Types' },
      { key: '/session/leave-positions', icon: <SolutionOutlined />, label: 'Opening Balances' },
    ] : []),
  ];
  const menu = (
    <Menu
      theme="dark"
      mode="inline"
      selectedKeys={[location.pathname]}
      items={items}
      onClick={({ key }) => {
        setMenuOpen(false);
        navigate(key);
      }}
      aria-label="Leave menu"
    />
  );

  return (
    <ConfigProvider theme={hrmsTheme}>
      <AntApp>
        <div className="min-h-screen" style={{ background: hrmsColors.background, color: hrmsColors.text }}>
          <header className="border-b border-stone-200 bg-white">
            <div className="mx-auto flex w-full max-w-7xl flex-wrap items-center gap-3 px-4 py-4">
              <p className="text-lg font-semibold text-[#111827]">Universal HRMS</p>
              <p className="rounded-full bg-stone-900 px-2 py-1 text-xs font-semibold uppercase tracking-wide text-white">Laravel session</p>
              <RealSessionLinks label="Leave navigation">
                <a className="font-semibold text-indigo-700" href="/company">Company</a>
                <SessionLogoutButton logout={logout} />
              </RealSessionLinks>
            </div>
          </header>
          <Layout className="mx-auto w-full max-w-7xl bg-transparent px-4 py-6" style={{ background: 'transparent' }}>
            {desktop ? (
              <Layout.Sider width={230} theme="dark" className="overflow-hidden rounded-xl">
                {menu}
              </Layout.Sider>
            ) : null}
            <Layout.Content className={desktop ? 'min-w-0 pl-6' : 'min-w-0'}>
              {desktop ? null : (
                <>
                  <Button
                    className="mb-4"
                    icon={<MenuOutlined />}
                    aria-label="Open leave menu"
                    aria-expanded={menuOpen}
                    aria-controls="leave-mobile-menu"
                    onClick={() => setMenuOpen(true)}
                  >
                    Menu
                  </Button>
                  <Drawer
                    title="Leave"
                    placement="left"
                    width={280}
                    open={menuOpen}
                    onClose={() => setMenuOpen(false)}
                    styles={{ body: { padding: 0, background: hrmsColors.sidebar } }}
                  >
                    <div id="leave-mobile-menu">{menu}</div>
                  </Drawer>
                </>
              )}
              <SessionLogoutError logout={logout} />
              <h1 className="mb-4 flex items-center gap-2 text-xl font-semibold"><AuditOutlined />{title}</h1>
              {access === null ? <p className="text-stone-600">Loading leave access.</p> : null}
              {access !== null && access.status !== 'ok' ? <Alert type="error" showIcon message={resultMessage(access)} /> : null}
              {grants ? children(grants) : null}
            </Layout.Content>
          </Layout>
        </div>
      </AntApp>
    </ConfigProvider>
  );
}
