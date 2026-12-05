import { Building2, CalendarCheck, CalendarDays, CheckCircle2, Clock, ShieldCheck, Users, Wallet } from 'lucide-react';
import { useEffect } from 'react';
import { useLocation, useNavigate } from 'react-router-dom';
import { PublicFrame, SIGN_IN_URL } from '../components/PublicFrame';
import { PRODUCT_NAME, PRODUCT_TAGLINE } from '../release';
import { useSession } from '../session';

/**
 * M1-COMMON-ACCESS (D-LOCAL-02): NREE HRMS product landing page.
 * Branding follows the legacy v0.8.9 entry page (reference only) with the
 * Crystal Blue palette. The only way in is the real sign-in at /login.
 */
const highlights = ['Company-aware workspaces', 'Configurable attendance and payroll policy', 'Audited approvals and maker-checker'] as const;

const modules = [
  {
    title: 'Employee Management',
    icon: Users,
    text: 'Employee records, employment history and organization masters, kept inside the company that owns them.',
  },
  {
    title: 'Attendance',
    icon: Clock,
    text: 'Punch recording, day results, corrections, missing-punch review and monthly attendance closing.',
  },
  {
    title: 'Shift & Roster',
    icon: CalendarDays,
    text: 'Shift assignment, monthly roster planning, review and publication, and the company calendar.',
  },
  {
    title: 'Leave Management',
    icon: CalendarCheck,
    text: 'Leave types, opening balances, employee requests and multi-level approvals.',
  },
  {
    title: 'Payroll Management',
    icon: Wallet,
    text: 'Salary structures, employee salary assignments and payroll policy versions.',
  },
  {
    title: 'Access and Control',
    icon: ShieldCheck,
    text: 'Company-scoped permissions, separation of duties and an audit trail for sensitive actions.',
  },
] as const;

export function LandingPage() {
  const { leavePreview } = useSession();
  const location = useLocation();
  const navigate = useNavigate();
  const ending = Boolean(location.state && typeof location.state === 'object' && 'endPreview' in location.state && (location.state as { endPreview?: boolean }).endPreview);

  useEffect(() => {
    document.title = PRODUCT_NAME;
  }, []);

  useEffect(() => {
    if (!ending) {
      return;
    }
    leavePreview();
    navigate('/', { replace: true });
  }, [ending, leavePreview, navigate]);

  return (
    <PublicFrame>
      <main>
        <section className="border-b border-[#e1e8f1] bg-gradient-to-br from-white via-[#EEF3F9] to-[#E0EDF9]">
          <div className="mx-auto grid w-full max-w-6xl gap-10 px-4 py-14 sm:py-20 lg:grid-cols-[minmax(0,1.3fr)_minmax(0,0.9fr)] lg:items-center">
            <div>
              <p className="text-xs font-semibold uppercase tracking-[0.18em] text-[#2879D1]">One platform · Multiple companies</p>
              <h1 className="mt-4 max-w-3xl text-4xl font-semibold tracking-tight text-[#173E6D] sm:text-5xl">People operations, connected.</h1>
              <p className="mt-5 max-w-2xl text-lg leading-8 text-[#3d5170]">
                {PRODUCT_NAME} brings employees, attendance, shift and roster, leave and payroll together in one
                company-aware workspace. Each company keeps its own records and its own rules.
              </p>
              <ul className="mt-6 space-y-2">
                {highlights.map((item) => (
                  <li key={item} className="flex items-center gap-2 text-sm font-medium text-[#285E96]">
                    <CheckCircle2 size={18} className="shrink-0 text-[#2879D1]" aria-hidden="true" />
                    {item}
                  </li>
                ))}
              </ul>
              <div className="mt-8 flex flex-wrap gap-3">
                <a
                  className="rounded-md bg-[#2879D1] px-5 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-[#285E96]"
                  href={SIGN_IN_URL}
                >
                  Sign in to {PRODUCT_NAME}
                </a>
                <a className="rounded-md border border-[#508CC2]/50 bg-white/70 px-5 py-2.5 text-sm font-semibold text-[#285E96] hover:bg-white" href="#modules">
                  Explore modules
                </a>
              </div>
            </div>
            <div className="rounded-2xl border border-white/20 bg-gradient-to-br from-[#173E6D] via-[#285E96] to-[#508CC2] p-6 text-white shadow-xl">
              <div className="flex items-center gap-3">
                <span className="flex h-10 w-10 items-center justify-center rounded-lg bg-white/15">
                  <Building2 size={22} aria-hidden="true" />
                </span>
                <div>
                  <p className="text-xs font-semibold uppercase tracking-wide text-[#E0EDF9]">Secure access</p>
                  <p className="text-lg font-semibold">Your workspace, your company</p>
                </div>
              </div>
              <p className="mt-4 text-sm leading-6 text-[#E0EDF9]">
                Sign in with your account. Every screen and action follows the permissions granted to you, within the
                company you are authorized to work in.
              </p>
              <a
                className="mt-6 inline-flex w-full items-center justify-center rounded-md bg-white px-4 py-2.5 text-sm font-semibold text-[#173E6D] hover:bg-[#EEF3F9]"
                href={SIGN_IN_URL}
              >
                Sign in
              </a>
              <p className="mt-4 text-xs text-[#E0EDF9]/80">{PRODUCT_TAGLINE}</p>
            </div>
          </div>
        </section>

        <section className="mx-auto w-full max-w-6xl scroll-mt-24 px-4 py-16" id="modules">
          <h2 className="text-2xl font-semibold text-[#173E6D]">Modules</h2>
          <p className="mt-3 max-w-3xl text-[#4a5d78]">Core human resources operations for multi-company organizations.</p>
          <ul className="mt-8 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            {modules.map((module) => {
              const Icon = module.icon;
              return (
                <li key={module.title} className="rounded-xl border border-[#e1e8f1] bg-white p-5 shadow-sm">
                  <span className="flex h-10 w-10 items-center justify-center rounded-lg bg-[#E0EDF9] text-[#2879D1]">
                    <Icon size={20} aria-hidden="true" />
                  </span>
                  <h3 className="mt-4 text-lg font-semibold text-[#173E6D]">{module.title}</h3>
                  <p className="mt-2 text-sm leading-6 text-[#4a5d78]">{module.text}</p>
                </li>
              );
            })}
          </ul>
        </section>
      </main>
    </PublicFrame>
  );
}
