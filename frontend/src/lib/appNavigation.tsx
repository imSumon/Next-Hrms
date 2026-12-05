import type { ReactNode } from 'react';
import {
  ApartmentOutlined,
  AuditOutlined,
  CalendarOutlined,
  CarryOutOutlined,
  CheckSquareOutlined,
  ClockCircleOutlined,
  ControlOutlined,
  FieldTimeOutlined,
  FileTextOutlined,
  IdcardOutlined,
  PlayCircleOutlined,
  ScheduleOutlined,
  SettingOutlined,
  SolutionOutlined,
  SyncOutlined,
  TeamOutlined,
  UserOutlined,
  WalletOutlined,
} from '@ant-design/icons';
import type { NavigationAccess } from './navigationAccess';

/**
 * UX-02B1: the one application menu. Every entry is an existing real /session
 * route, shown only when the member holds the access its page already requires
 * (see navigationAccess); demo routes (/, /preview, /admin, /ess) are never
 * listed. Hiding an entry is convenience only; the backend enforces every grant.
 */
export type NavItem = { key: string; label: string; icon: ReactNode };
export type NavGroup = { key: string; label: string; icon: ReactNode; children: NavItem[] };

export function navigationTree(access: NavigationAccess): NavGroup[] {
  const groups: NavGroup[] = [
    {
      key: 'dashboard',
      label: 'Dashboard',
      icon: <ClockCircleOutlined />,
      children: access.attendance ? [
        { key: '/session/dashboard', label: 'Dashboard', icon: <ClockCircleOutlined /> },
      ] : [],
    },
    {
      key: 'organization', label: 'Organization', icon: <ApartmentOutlined />, children: [
        // Open to every member of the active company (as the former top links were).
        { key: '/session/departments', label: 'Departments', icon: <ApartmentOutlined /> },
        { key: '/session/designations', label: 'Designations', icon: <IdcardOutlined /> },
        ...(access.initialDepartmentApprovals ? [{ key: '/session/initial-department-approvals', label: 'Department Approvals', icon: <CheckSquareOutlined /> }] : []),
      ],
    },
    {
      key: 'employees', label: 'Employee Management', icon: <TeamOutlined />, children: [
        // UX-NAV-01B: only when the directory answers 200 (employee managers and operational grants).
        ...(access.directory ? [{ key: '/session/employees', label: 'Employee Directory', icon: <TeamOutlined /> }] : []),
      ],
    },
    {
      key: 'attendance', label: 'Attendance', icon: <ClockCircleOutlined />, children: [
        ...(access.attendance ? [
          
          { key: '/session/attendance/dashboard', label: 'Attendance Dashboard', icon: <ClockCircleOutlined /> },
          { key: '/session/attendance', label: 'Punches & Day Results', icon: <FieldTimeOutlined /> },
          { key: '/session/attendance/identities', label: 'Punch Identities', icon: <IdcardOutlined /> },
          { key: '/session/attendance/processing', label: 'Attendance Processing', icon: <PlayCircleOutlined /> },
          { key: '/session/attendance/recalculation', label: 'Attendance Recalculation', icon: <SyncOutlined /> },
        ] : []),
        ...(access.correctionDecisions ? [{ key: '/session/attendance/correction-approvals', label: 'Correction Approvals', icon: <CheckSquareOutlined /> }] : []),
        ...(access.missingPunchDecisions ? [{ key: '/session/attendance/missing-punch-approvals', label: 'Missing-Punch Approvals', icon: <CheckSquareOutlined /> }] : []),
        ...(access.periods ? [{ key: '/session/attendance/periods', label: 'Periods & Closing', icon: <AuditOutlined /> }] : []),
      ],
    },
    {
      key: 'shift-roster', label: 'Shift & Roster', icon: <ScheduleOutlined />, children: [
        ...(access.attendanceSetup ? [{ key: '/session/attendance/setup', label: 'Attendance Setup', icon: <SettingOutlined /> }] : []),
        ...(access.roster ? [
          { key: '/session/shift-roster/assignments', label: 'Employee Shift Assignment', icon: <TeamOutlined /> },
          { key: '/session/shift-roster/roster', label: 'Monthly Roster Planning', icon: <CalendarOutlined /> },
        ] : []),
        ...(access.attendanceSetup ? [{ key: '/session/shift-roster/calendar', label: 'Company Calendar', icon: <CarryOutOutlined /> }] : []),
      ],
    },
    {
      key: 'leave', label: 'Leave Management', icon: <FileTextOutlined />, children: [
        ...(access.leaveApprovals ? [{ key: '/session/leave/approvals', label: 'Leave Approvals', icon: <CheckSquareOutlined /> }] : []),
        ...(access.leaveHr ? [{ key: '/session/leave/hr', label: 'HR Leave', icon: <TeamOutlined /> }] : []),
        ...(access.leaveTypes ? [{ key: '/session/leave-types', label: 'Leave Types', icon: <FileTextOutlined /> }] : []),
        ...(access.leavePositions ? [{ key: '/session/leave-positions', label: 'Leave Opening Balances', icon: <SolutionOutlined /> }] : []),
      ],
    },
    {
      key: 'payroll', label: 'Payroll Management', icon: <WalletOutlined />, children: [
        ...(access.salarySetup ? [
          { key: '/session/payroll/salary-setup', label: 'Salary Setup', icon: <SettingOutlined /> },
          { key: '/session/payroll/employee-salary', label: 'Employee Salary', icon: <TeamOutlined /> },
          { key: '/session/payroll/salary-assignment-status', label: 'Salary Assignment Status', icon: <AuditOutlined /> },
        ] : []),
        ...(access.payrollPolicy ? [{ key: '/session/payroll/policy', label: 'Payroll Policy', icon: <ControlOutlined /> }] : []),
      ],
    },
    {
      key: 'self-service', label: 'Self-Service', icon: <UserOutlined />, children: [
        ...(access.employeeId ? [{ key: `/session/employees/${access.employeeId}`, label: 'My Profile', icon: <UserOutlined /> }] : []),
        ...(access.leaveSelf ? [{ key: '/session/leave', label: 'My Leave', icon: <FileTextOutlined /> }] : []),
        { key: '/session/my-roster', label: 'My Roster', icon: <CalendarOutlined /> },
      ],
    },
  ];

  return groups.filter((group) => group.children.length > 0);
}

/**
 * The menu group and item for a path, for breadcrumbs, the open submenu and the
 * highlighted entry (UX-NAV-01A): the exact entry, otherwise the longest entry
 * the path lies under (a record page such as /session/departments/:id highlights
 * Departments). Null when the path is not under any menu entry.
 */
export function locate(tree: NavGroup[], pathname: string): { group: NavGroup; item: NavItem } | null {
  let best: { group: NavGroup; item: NavItem } | null = null;
  for (const group of tree) {
    for (const item of group.children) {
      const matches = pathname === item.key || pathname.startsWith(`${item.key}/`);
      if (matches && (best === null || item.key.length > best.item.key.length)) {
        best = { group, item };
      }
    }
  }
  return best;
}

/**
 * UX-NAV-01A: the first workspace the member may open, in this order; every
 * candidate is an existing menu entry guarded by the same access check. A member
 * with none of them lands on My Roster, which every member may open.
 */
export function landingPath(access: NavigationAccess): string {
  const candidates: Array<[boolean, string]> = [
    [access.attendance, '/session/dashboard'],
    [access.attendance, '/session/attendance/dashboard'],
    [access.periods, '/session/attendance/periods'],
    [access.leaveApprovals, '/session/leave/approvals'],
    [access.correctionDecisions, '/session/attendance/correction-approvals'],
    [access.missingPunchDecisions, '/session/attendance/missing-punch-approvals'],
    [access.leaveHr, '/session/leave/hr'],
    [access.roster, '/session/shift-roster/roster'],
    [access.attendanceSetup, '/session/attendance/setup'],
    [access.salarySetup, '/session/payroll/salary-setup'],
    [access.payrollPolicy, '/session/payroll/policy'],
    [access.initialDepartmentApprovals, '/session/initial-department-approvals'],
    [access.directory, '/session/employees'],
    [access.leaveSelf, '/session/leave'],
  ];
  return candidates.find(([allowed]) => allowed)?.[1] ?? '/session/my-roster';
}
