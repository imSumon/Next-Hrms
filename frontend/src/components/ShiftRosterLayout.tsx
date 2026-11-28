import { useEffect, useState, type ReactNode } from 'react';
import { AuditOutlined, CalendarOutlined, CarryOutOutlined, ClockCircleOutlined, ControlOutlined, MenuOutlined, PlayCircleOutlined, ScheduleOutlined, SettingOutlined, SyncOutlined, TeamOutlined, WalletOutlined } from '@ant-design/icons';
import { App as AntApp, Button, ConfigProvider, Drawer, Grid, Layout, Menu } from 'antd';
import { useLocation, useNavigate } from 'react-router-dom';
import { useNavigationAccess, type NavigationAccess } from '../lib/navigationAccess';
import { ActiveCompanyGuard, ActiveCompanyTag, companyAllowsContent, useActiveCompany } from './ActiveCompanyIndicator';
import { hrmsColors, hrmsTheme } from '../theme';
import { RealSessionLinks } from './RealSessionLinks';
import { SessionLogoutButton, SessionLogoutError, SignedOutScreen, useSessionLogout } from './SessionLogout';

/**
 * Menu entries the member may open: attendance pages need the punch-recording
 * writer, Periods & Payroll needs the writer or a period or payroll grant,
 * setup and calendar need manage_attendance_setup, assignments and roster
 * planning need manage_roster. My Roster is self-service.
 */
function menuItems(access: NavigationAccess) {
  const shiftRoster = [
    access.attendanceSetup ? { key: '/session/attendance/setup', icon: <SettingOutlined />, label: 'Attendance Setup' } : null,
    access.roster ? { key: '/session/shift-roster/assignments', icon: <TeamOutlined />, label: 'Employee Shift Assignment' } : null,
    access.roster ? { key: '/session/shift-roster/roster', icon: <CalendarOutlined />, label: 'Monthly Roster Planning' } : null,
    access.attendanceSetup ? { key: '/session/shift-roster/calendar', icon: <CarryOutOutlined />, label: 'Company Calendar' } : null,
  ].filter((item) => item !== null);
  const payroll = [
    access.salarySetup ? { key: '/session/payroll/salary-setup', icon: <SettingOutlined />, label: 'Salary Setup' } : null,
    access.salarySetup ? { key: '/session/payroll/employee-salary', icon: <TeamOutlined />, label: 'Employee Salary' } : null,
    access.salarySetup ? { key: '/session/payroll/salary-assignment-status', icon: <AuditOutlined />, label: 'Salary Assignment Status' } : null,
    access.payrollPolicy ? { key: '/session/payroll/policy', icon: <ControlOutlined />, label: 'Payroll Policy' } : null,
  ].filter((item) => item !== null);

  return [
    access.attendance ? { key: '/session/attendance/dashboard', icon: <ClockCircleOutlined />, label: 'Attendance dashboard' } : null,
    shiftRoster.length > 0 ? { key: 'shift-roster', icon: <ScheduleOutlined />, label: 'Shift & Roster', children: shiftRoster } : null,
    access.attendance ? { key: '/session/attendance/processing', icon: <PlayCircleOutlined />, label: 'Attendance Processing' } : null,
    access.attendance ? { key: '/session/attendance/recalculation', icon: <SyncOutlined />, label: 'Attendance Recalculation' } : null,
    access.periods ? { key: '/session/attendance/periods', icon: <AuditOutlined />, label: 'Periods & Payroll' } : null,
    // PAY-M1c-1: Payroll Management, only implemented pages. Salary pages need manage_salary_structure;
    // PAY-M2A-UI: Payroll Policy needs manage_payroll_policy. The group appears when either is held.
    payroll.length > 0 ? { key: 'payroll-management', icon: <WalletOutlined />, label: 'Payroll Management', children: payroll } : null,
    { key: '/session/my-roster', icon: <CalendarOutlined />, label: 'My Roster' },
  ].filter((item) => item !== null);
}

/**
 * Prototype v0.9.57 Shift & Roster workspace inside the existing session shell:
 * the application header, links, company switch and logout are unchanged.
 */
export function ShiftRosterLayout({ title, children }: { title: string; children: ReactNode }) {
  const logout = useSessionLogout();
  const location = useLocation();
  const navigate = useNavigate();
  const access = useNavigationAccess();
  // PAY-M1c-T2-F2: authoritative active company; page content waits for it and hides on a change.
  const company = useActiveCompany();
  // Below lg the menu opens in a drawer instead of a sidebar that squeezes the page.
  const desktop = Grid.useBreakpoint().lg !== false;
  const [menuOpen, setMenuOpen] = useState(false);

  useEffect(() => {
    setMenuOpen(false);
  }, [location.pathname, desktop]);

  if (logout.state === 'signed_out') {
    return <SignedOutScreen />;
  }

  const menu = (
    <Menu
      theme="dark"
      mode="inline"
      selectedKeys={[location.pathname]}
      defaultOpenKeys={['shift-roster', 'payroll-management']}
      items={menuItems(access)}
      onClick={({ key }) => {
        setMenuOpen(false);
        navigate(key);
      }}
      aria-label="Shift and roster menu"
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
              <ActiveCompanyTag company={company} />
              <RealSessionLinks label="Shift and roster navigation">
                <a className="font-semibold text-indigo-700" href="/company">Company</a>
                <SessionLogoutButton logout={logout} />
              </RealSessionLinks>
            </div>
          </header>
          <Layout className="mx-auto w-full max-w-7xl bg-transparent px-4 py-6" style={{ background: 'transparent' }}>
            {desktop ? (
              <Layout.Sider width={250} theme="dark" className="overflow-hidden rounded-xl">
                {menu}
              </Layout.Sider>
            ) : null}
            <Layout.Content className={desktop ? 'min-w-0 pl-6' : 'min-w-0'}>
              {desktop ? null : (
                <>
                  <Button
                    className="mb-4"
                    icon={<MenuOutlined />}
                    aria-label="Open shift and roster menu"
                    aria-expanded={menuOpen}
                    aria-controls="shift-roster-mobile-menu"
                    onClick={() => setMenuOpen(true)}
                  >
                    Menu
                  </Button>
                  <Drawer
                    title="Shift & Roster"
                    placement="left"
                    width={280}
                    open={menuOpen}
                    onClose={() => setMenuOpen(false)}
                    styles={{ body: { padding: 0, background: hrmsColors.sidebar } }}
                  >
                    <div id="shift-roster-mobile-menu">{menu}</div>
                  </Drawer>
                </>
              )}
              <SessionLogoutError logout={logout} />
              <h1 className="mb-4 text-xl font-semibold">{title}</h1>
              <ActiveCompanyGuard company={company} />
              {companyAllowsContent(company) ? children : null}
            </Layout.Content>
          </Layout>
        </div>
      </AntApp>
    </ConfigProvider>
  );
}
