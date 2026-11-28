import { useEffect, useState } from 'react';
import { fetchAttendancePeriods, fetchAttendanceSetup, fetchLeaveImpacts } from './attendanceWorkflowApi';
import { fetchApprovals } from './initialDepartmentApprovalApi';
import { fetchLeaveAccess } from './leaveApi';
import { fetchRosterOptions } from './rosterApi';
import { fetchPolicies } from './payrollPolicyApi';
import { fetchSalaryHeads } from './salaryStructureApi';

export type NavigationAccess = {
  leaveTypes: boolean;
  leavePositions: boolean;
  attendance: boolean;
  periods: boolean;
  roster: boolean;
  attendanceSetup: boolean;
  initialDepartmentApprovals: boolean;
  salarySetup: boolean;
  payrollPolicy: boolean;
};

const noAccess: NavigationAccess = { leaveTypes: false, leavePositions: false, attendance: false, periods: false, roster: false, attendanceSetup: false, initialDepartmentApprovals: false, salarySetup: false, payrollPolicy: false };

let cached: Promise<NavigationAccess> | null = null;

/**
 * Which administrative navigation entries the signed-in member may open in the
 * active company. Each flag comes from an existing endpoint guarded by the same
 * backend grant as the linked page: leave access (leave-position writer and
 * confirmer), the leave-impact list (punch-recording writer), the period list
 * (punch-recording writer or a period or payroll grant), roster options
 * (manage_roster), the setup snapshot (manage_attendance_setup) and the salary
 * head list (manage_salary_structure, PAY-M1c-1) and the payroll policy list
 * (manage_payroll_policy, PAY-M2A-UI). A refusal
 * only hides the entry; the backend still decides access. Asked once per page
 * load; changing the active company goes through the /company page, which
 * reloads the application.
 */
export function navigationAccess(): Promise<NavigationAccess> {
  cached ??= Promise.all([fetchLeaveAccess(), fetchLeaveImpacts(), fetchAttendancePeriods(), fetchRosterOptions(), fetchAttendanceSetup(), fetchApprovals(), fetchSalaryHeads(), fetchPolicies()]).then(([leave, impacts, periods, roster, setup, approvals, salaryHeads, policies]) => ({
    leaveTypes: leave.status === 'ok' && leave.body.writer,
    leavePositions: leave.status === 'ok' && (leave.body.writer || leave.body.confirmer),
    attendance: impacts.status === 'ok',
    periods: periods.status === 'ok',
    roster: roster.status === 'ok',
    attendanceSetup: setup.status === 'ok',
    // The grant-protected approval list (approve_initial_employment_facts).
    initialDepartmentApprovals: approvals.status === 'ok',
    // Shown only when the grant-protected salary head list answers 200.
    salarySetup: salaryHeads.status === 'ok',
    // Shown only when the grant-protected payroll policy list answers 200.
    payrollPolicy: policies.status === 'ok',
  }));
  return cached;
}

export function useNavigationAccess(): NavigationAccess {
  const [access, setAccess] = useState<NavigationAccess>(noAccess);

  useEffect(() => {
    let active = true;
    navigationAccess().then((next) => {
      if (active) {
        setAccess(next);
      }
    });
    return () => {
      active = false;
    };
  }, []);

  return access;
}
