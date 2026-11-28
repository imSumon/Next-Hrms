# Universal HRMS — Development Backlog

Items deferred to a later milestone. Nothing here is implemented or approved for implementation until it is scheduled.

## Public landing page (deferred, recorded 2026-11-07)

Current state: `frontend/src/pages/LandingPage.tsx` and `frontend/src/components/PublicFrame.tsx` serve the public route `/` on the Vite frontend (`http://localhost:5174/`). Laravel's own `/` still returns the stock `resources/views/welcome.blade.php`. These stay unchanged until this item is scheduled.

- [ ] Align public landing page branding with the approved NREE / Pro-Edge design (prototype v0.9.57 entry screen: `public/legacy-prototype/Next-HRMS-Prototype-v0.8.9/index.html` in `next-hrms-prototype-git`, reference only).
- [ ] Update outdated feature descriptions (the page still lists attendance, leave and payroll as not available).
- [ ] Connect public Sign In / Get Started buttons to real authentication (`/login`), keeping company selection and the existing `/session` dashboards.
- [ ] Preserve the optional demo preview (`/preview/*`) separately and label it as a demo, without demo credentials or mock authentication.
- [ ] Review Laravel's stock welcome page routing for `/` (keep, replace, or redirect to the frontend).

## ATT-CALENDAR-01 follow-ups (recorded 2026-11-07)

- [ ] **Phase 1 (approved D11, deferred):** roster draft generator that creates draft weekly-off and holiday roster entries from the company calendar, as in prototype v0.9.57. Drafts never affect attendance. Implement after the core calendar workflow is stable. Do not move to Phase 2 without approval.

## ATT-ROSTER-01 follow-ups (recorded 2026-11-07)

- [x] Declare `dayjs` explicitly in `frontend/package.json` (declared as `^1.11.23`; previously transitive via `antd`).
- [ ] Published roster revision and cancellation workflow with audit.
- [ ] Separate authority for reopening a locked roster month, if required (today `manage_roster` plus a mandatory reason).
- [ ] Explicit recalculation tool for impacted employee-days reported by schedule changes.
- [ ] Day-off results reference the employee's assigned shift version; review whether a nullable shift reference is preferred.
- [ ] Automated concurrency test for simultaneous assignments (the guard is a row lock).
- [ ] Frontend automated tests for the Shift & Roster pages.
