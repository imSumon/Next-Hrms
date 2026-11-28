import type { ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { useNavigationAccess } from '../lib/navigationAccess';

/**
 * Employee, organization and self-service links are open to every member of the
 * active company. Administrative links appear only when the member holds the
 * grant their page needs; see navigationAccess().
 */
export function RealSessionLinks({ label, children }: { label: string; children?: ReactNode }) {
  const access = useNavigationAccess();

  return (
    <nav className="ml-auto flex flex-wrap items-center gap-4 text-sm" aria-label={label}>
      <Link className="font-semibold text-indigo-700" to="/session/employees">Employees</Link>
      <Link className="font-semibold text-indigo-700" to="/session/departments">Departments</Link>
      <Link className="font-semibold text-indigo-700" to="/session/designations">Designations</Link>
      <Link className="font-semibold text-indigo-700" to="/session/leave">Leave</Link>
      {access.leaveTypes ? <Link className="font-semibold text-indigo-700" to="/session/leave-types">Leave types</Link> : null}
      {access.leavePositions ? <Link className="font-semibold text-indigo-700" to="/session/leave-positions">Leave positions</Link> : null}
      {access.attendance ? <Link className="font-semibold text-indigo-700" to="/session/attendance/dashboard">Attendance</Link> : null}
      {access.periods ? <Link className="font-semibold text-indigo-700" to="/session/attendance/periods">Periods &amp; Payroll</Link> : null}
      {access.attendanceSetup ? <Link className="font-semibold text-indigo-700" to="/session/attendance/setup">Attendance setup</Link> : null}
      {access.attendanceSetup ? <Link className="font-semibold text-indigo-700" to="/session/shift-roster/calendar">Company calendar</Link> : null}
      {access.roster ? <Link className="font-semibold text-indigo-700" to="/session/shift-roster/roster">Shift &amp; Roster</Link> : null}
      {access.initialDepartmentApprovals ? <Link className="font-semibold text-indigo-700" to="/session/initial-department-approvals">Department approvals</Link> : null}
      {access.salarySetup ? <Link className="font-semibold text-indigo-700" to="/session/payroll/salary-setup">Salary Setup</Link> : null}
      {access.salarySetup ? <Link className="font-semibold text-indigo-700" to="/session/payroll/employee-salary">Employee Salary</Link> : null}
      {access.salarySetup ? <Link className="font-semibold text-indigo-700" to="/session/payroll/salary-assignment-status">Salary Assignment Status</Link> : null}
      {access.payrollPolicy ? <Link className="font-semibold text-indigo-700" to="/session/payroll/policy">Payroll Policy</Link> : null}
      <Link className="font-semibold text-indigo-700" to="/session/my-roster">My Roster</Link>
      {children}
    </nav>
  );
}
