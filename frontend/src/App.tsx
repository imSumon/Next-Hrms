import { RealSessionHROperationsDashboardPage } from './pages/RealSessionHROperationsDashboardPage';
import { PersistentSessionLayout } from './components/PersistentSessionLayout';
import { PlatformCompaniesPage } from './pages/PlatformCompaniesPage';
import { PlatformDashboardPage } from './pages/PlatformDashboardPage';
import { PlatformAdministratorsPage } from './pages/PlatformAdministratorsPage';
import { PlatformAuditPage } from './pages/PlatformAuditPage';
import { PlatformCompanyAccessPage } from './pages/PlatformCompanyAccessPage';
import { lazy, Suspense, type ReactNode } from 'react';
import { Navigate, Route, Routes } from 'react-router-dom';
import { CompanyHistory } from './components/CompanyHistory';
import { SessionAccessGuard } from './components/SessionAccessGuard';
import { RequirePreview } from './components/RequirePreview';
import { BranchCreatePage } from './pages/BranchCreatePage';
import { BranchDetailsPage } from './pages/BranchDetailsPage';
import { BranchDirectoryPage } from './pages/BranchDirectoryPage';
import { BranchEditPage } from './pages/BranchEditPage';
import { ChooseCompanyPage } from './pages/ChooseCompanyPage';
import { DemoEntryPage } from './pages/DemoEntryPage';
import { EmployeeCreatePage } from './pages/EmployeeCreatePage';
import { EmployeeDirectoryPage } from './pages/EmployeeDirectoryPage';
import { EmployeeEditPage } from './pages/EmployeeEditPage';
import { EmployeeProfilePage } from './pages/EmployeeProfilePage';
import { EpisodeCreatePage } from './pages/EpisodeCreatePage';
import { EpisodeEditPage } from './pages/EpisodeEditPage';
import { EssHomePage } from './pages/EssHomePage';
import { LandingPage } from './pages/LandingPage';
import { OrganizationNodePage } from './pages/OrganizationNodePage';
import { OrganizationPage } from './pages/OrganizationPage';
import { PreviewMissingPage } from './pages/PreviewMissingPage';
import { RealSessionAttendanceDashboardPage } from './pages/RealSessionAttendanceDashboardPage';
import { RealSessionAttendancePage } from './pages/RealSessionAttendancePage';
import { RealSessionAttendancePeriodsPage } from './pages/RealSessionAttendancePeriodsPage';
import { RealSessionCorrectionApprovalsPage } from './pages/RealSessionCorrectionApprovalsPage';
import { RealSessionMissingPunchApprovalsPage } from './pages/RealSessionMissingPunchApprovalsPage';
import { RealSessionDirectoryPage } from './pages/RealSessionDirectoryPage';
import { RealSessionInitialDepartmentApprovalsPage } from './pages/RealSessionInitialDepartmentApprovalsPage';
import { RealSessionLeavePositionsPage } from './pages/RealSessionLeavePositionsPage';
import { RealSessionLeaveTypesPage } from './pages/RealSessionLeaveTypesPage';
import { RealSessionDesignationsPage, RealSessionDepartmentsPage } from './pages/RealSessionMasterPage';
import { RealSessionProfilePage } from './pages/RealSessionProfilePage';
import { RealSessionPunchIdentitiesPage } from './pages/RealSessionPunchIdentitiesPage';
import { SessionLandingPage } from './pages/SessionLandingPage';
import { SignInPage } from './pages/SignInPage';
import { AdminShell } from './shells/AdminShell';
import { EssShell } from './shells/EssShell';

const RealSessionShiftAssignmentPage = lazy(() => import('./pages/RealSessionShiftAssignmentPage').then((module) => ({ default: module.RealSessionShiftAssignmentPage })));
const RealSessionRosterPlanningPage = lazy(() => import('./pages/RealSessionRosterPlanningPage').then((module) => ({ default: module.RealSessionRosterPlanningPage })));
const RealSessionMyRosterPage = lazy(() => import('./pages/RealSessionMyRosterPage').then((module) => ({ default: module.RealSessionMyRosterPage })));
const RealSessionMyLeavePage = lazy(() => import('./pages/RealSessionMyLeavePage').then((module) => ({ default: module.RealSessionMyLeavePage })));
const RealSessionLeaveApprovalsPage = lazy(() => import('./pages/RealSessionLeaveApprovalsPage').then((module) => ({ default: module.RealSessionLeaveApprovalsPage })));
const RealSessionLeaveHrPage = lazy(() => import('./pages/RealSessionLeaveHrPage').then((module) => ({ default: module.RealSessionLeaveHrPage })));
const RealSessionAttendanceBatchPage = lazy(() => import('./pages/RealSessionAttendanceBatchPage').then((module) => ({ default: module.RealSessionAttendanceBatchPage })));
const RealSessionAttendanceRecalculationPage = lazy(() => import('./pages/RealSessionAttendanceRecalculationPage').then((module) => ({ default: module.RealSessionAttendanceRecalculationPage })));
const RealSessionAttendanceSetupPage = lazy(() => import('./pages/RealSessionAttendanceSetupPage').then((module) => ({ default: module.RealSessionAttendanceSetupPage })));
const RealSessionCompanyCalendarPage = lazy(() => import('./pages/RealSessionCompanyCalendarPage').then((module) => ({ default: module.RealSessionCompanyCalendarPage })));
const RealSessionSalaryStructurePage = lazy(() => import('./pages/RealSessionSalaryStructurePage').then((module) => ({ default: module.RealSessionSalaryStructurePage })));
const RealSessionEmployeeSalaryPage = lazy(() => import('./pages/RealSessionEmployeeSalaryPage').then((module) => ({ default: module.RealSessionEmployeeSalaryPage })));
const RealSessionSalaryAssignmentStatusPage = lazy(() => import('./pages/RealSessionSalaryAssignmentStatusPage').then((module) => ({ default: module.RealSessionSalaryAssignmentStatusPage })));
const RealSessionPayrollPolicyPage = lazy(() => import('./pages/RealSessionPayrollPolicyPage').then((module) => ({ default: module.RealSessionPayrollPolicyPage })));

function ShiftRosterRoute({ children }: { children: ReactNode }) {
  return <Suspense fallback={<p className="px-4 py-8 text-stone-600">Loading…</p>}>{children}</Suspense>;
}

export function App() {
  return (
    <>
      <CompanyHistory />
      <SessionAccessGuard>
      <Routes>
      <Route path="/" element={<LandingPage />} />
      {/* UX-NAV-01A: sign-in and company selection land here; it opens the first permitted workspace. */}
      {/* M3-B: platform workspace (no company context; access re-checked by PlatformShell and the API). */}
      <Route path="/platform" element={<PlatformDashboardPage />} />
      <Route path="/platform/companies" element={<PlatformCompaniesPage />} />
      <Route path="/platform/companies/:companyId/access" element={<PlatformCompanyAccessPage />} />
      <Route path="/platform/administrators" element={<PlatformAdministratorsPage />} />
      <Route path="/platform/audit" element={<PlatformAuditPage />} />
      <Route path="/session" element={<SessionLandingPage />} />
      <Route path="/session/dashboard" element={<RealSessionHROperationsDashboardPage />} />
      <Route path="/session/employees" element={<RealSessionDirectoryPage />} />
      <Route path="/session/employees/:employeeId" element={<RealSessionProfilePage />} />
      <Route element={<PersistentSessionLayout />}>
        <Route path="/session/departments" element={<RealSessionDepartmentsPage />} />
        <Route path="/session/departments/:recordId" element={<RealSessionDepartmentsPage />} />
        <Route path="/session/designations" element={<RealSessionDesignationsPage />} />
        <Route path="/session/designations/:recordId" element={<RealSessionDesignationsPage />} />
        <Route path="/session/attendance/dashboard" element={<RealSessionAttendanceDashboardPage />} />
      </Route>
      <Route path="/session/leave-types" element={<RealSessionLeaveTypesPage />} />
      <Route path="/session/leave-types/:recordId" element={<RealSessionLeaveTypesPage />} />
      <Route path="/session/attendance" element={<RealSessionAttendancePage />} />
      <Route path="/session/attendance/periods" element={<RealSessionAttendancePeriodsPage />} />
      <Route path="/session/attendance/correction-approvals" element={<RealSessionCorrectionApprovalsPage />} />
      <Route path="/session/attendance/missing-punch-approvals" element={<RealSessionMissingPunchApprovalsPage />} />
      <Route path="/session/attendance/identities" element={<RealSessionPunchIdentitiesPage />} />
      <Route path="/session/attendance/setup" element={<ShiftRosterRoute><RealSessionAttendanceSetupPage /></ShiftRosterRoute>} />
      <Route path="/session/shift-roster/assignments" element={<ShiftRosterRoute><RealSessionShiftAssignmentPage /></ShiftRosterRoute>} />
      <Route path="/session/shift-roster/roster" element={<ShiftRosterRoute><RealSessionRosterPlanningPage /></ShiftRosterRoute>} />
      <Route path="/session/leave" element={<ShiftRosterRoute><RealSessionMyLeavePage /></ShiftRosterRoute>} />
      <Route path="/session/leave/approvals" element={<ShiftRosterRoute><RealSessionLeaveApprovalsPage /></ShiftRosterRoute>} />
      <Route path="/session/leave/hr" element={<ShiftRosterRoute><RealSessionLeaveHrPage /></ShiftRosterRoute>} />
      <Route path="/session/attendance/processing" element={<ShiftRosterRoute><RealSessionAttendanceBatchPage /></ShiftRosterRoute>} />
      <Route path="/session/attendance/recalculation" element={<ShiftRosterRoute><RealSessionAttendanceRecalculationPage /></ShiftRosterRoute>} />
      <Route path="/session/shift-roster/calendar" element={<ShiftRosterRoute><RealSessionCompanyCalendarPage /></ShiftRosterRoute>} />
      <Route path="/session/my-roster" element={<ShiftRosterRoute><RealSessionMyRosterPage /></ShiftRosterRoute>} />
      <Route path="/session/payroll/salary-setup" element={<ShiftRosterRoute><RealSessionSalaryStructurePage /></ShiftRosterRoute>} />
      <Route path="/session/payroll/employee-salary" element={<ShiftRosterRoute><RealSessionEmployeeSalaryPage /></ShiftRosterRoute>} />
      <Route path="/session/payroll/salary-assignment-status" element={<ShiftRosterRoute><RealSessionSalaryAssignmentStatusPage /></ShiftRosterRoute>} />
      <Route path="/session/payroll/policy" element={<ShiftRosterRoute><RealSessionPayrollPolicyPage /></ShiftRosterRoute>} />
      <Route path="/session/initial-department-approvals" element={<RealSessionInitialDepartmentApprovalsPage />} />
      <Route path="/session/leave-positions" element={<RealSessionLeavePositionsPage />} />
      <Route path="/session/leave-positions/:recordId" element={<RealSessionLeavePositionsPage />} />
      <Route path="/preview/sign-in" element={<SignInPage />} />
      <Route path="/preview/demo" element={<DemoEntryPage />} />
      <Route path="/preview/company" element={<ChooseCompanyPage />} />
      <Route
        path="/admin"
        element={
          <RequirePreview>
            <AdminShell />
          </RequirePreview>
        }
      >
        <Route index element={<Navigate to="employees" replace />} />
        <Route path="employees" element={<EmployeeDirectoryPage />} />
        <Route path="employees/new" element={<EmployeeCreatePage />} />
        <Route path="employees/:employeeId/episodes/new" element={<EpisodeCreatePage />} />
        <Route path="employees/:employeeId/episodes/:episodeId/edit" element={<EpisodeEditPage />} />
        <Route path="employees/:employeeId" element={<EmployeeProfilePage />} />
        <Route path="employees/:employeeId/edit" element={<EmployeeEditPage />} />
        <Route path="branches" element={<BranchDirectoryPage />} />
        <Route path="branches/new" element={<BranchCreatePage />} />
        <Route path="branches/:branchId" element={<BranchDetailsPage />} />
        <Route path="branches/:branchId/edit" element={<BranchEditPage />} />
        <Route path="organization" element={<OrganizationPage />} />
        <Route path="organization/:nodeId" element={<OrganizationNodePage />} />
        <Route path="*" element={<PreviewMissingPage home="/admin/employees" homeLabel="Back to employees" />} />
      </Route>
      <Route
        path="/ess"
        element={
          <RequirePreview>
            <EssShell />
          </RequirePreview>
        }
      >
        <Route index element={<EssHomePage />} />
        <Route
          path="*"
          element={<PreviewMissingPage home="/ess" homeLabel="Back to my profile" linkClassName="font-semibold text-teal-800" />}
        />
      </Route>
      <Route path="*" element={<Navigate to="/" replace />} />
    </Routes>
      </SessionAccessGuard>
    </>
  );
}
