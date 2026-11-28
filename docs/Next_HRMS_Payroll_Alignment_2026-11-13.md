# Next-HRMS — Payroll Requirements & Environment Alignment

**Checkpoint date:** 13 November 2026  
**Status:** Business requirements baseline closed for current review; implementation **NOT authorized**  
**Audience:** Product Owner, HR, Payroll, Finance, Engineering, QA/UAT  
**Source:** PAY-D01–PAY-D15 confirmations in the requirements discussion and Claude's supplied P1-ENV-AUDIT-01 read-only report.

## Executive decision

The payroll requirements discussion is closed at **PAY-D15**. All fifteen decisions are confirmed as a **provisional business baseline** for revalidation when core Next-HRMS development matures. **PAY-TAX-01** is recorded as a provisional compliance-review item, not a confirmed design or permission to reduce statutory withholding. The Phase 1 priority remains **Attendance + Shift/Roster + Monthly Attendance Closing**, with end-to-end working flows and UAT before advanced Phase 2 features. No new development, Git operation, database change, server restart or deployment is approved by this report.

## 1. Confirmed payroll decision register

| ID | Confirmed decision | Core control / implication |
|---|---|---|
| PAY-D01 | Management-authorized additions/deductions, via direct authorized entry or request/approval | Reason, evidence, authorization, audit; no silent overwrite |
| PAY-D02 | Company- and benefit-head-configurable automatic, HR-entered or combined calculation | Avoid duplicate payment; protect statutory rules |
| PAY-D03 | Flexible full/partial/instalment disbursements and configurable payment authority | Track transaction, reference, status and outstanding balance |
| PAY-D04 | Controlled payroll reopening before payment begins; supplementary adjustments after payment starts | Preserve original approved/payable history |
| PAY-D05 | Configurable payment corrections and reversals | Linked immutable history, reason, evidence and reconciliation |
| PAY-D06 | Independent payroll cycles | Prior unpaid salaries do not block next cycle or become new earnings |
| PAY-D07 | Company-configurable separate/combined outstanding settlements | Allocate each payment to its original payroll month |
| PAY-D08 | Company-configurable employee final-settlement approvals | ELM-linked clearances, entitlements, recoveries and legal deadlines |
| PAY-D09 | Configurable salary advances, loans and recovery schedules | Separate ledger, pauses/early settlement, lawful deduction controls |
| PAY-D10 | Company-configurable payroll report access | Protected audit records, company/employee data scope, reconcilable reports |
| PAY-D11 | Company-configurable attendance/payroll periods, cutoffs and payment schedules | Statutory deadlines, controlled late corrections and exceptions |
| PAY-D12 | Multiple company-configurable payroll groups | Independent of department/unit/branch; effective-dated membership |
| PAY-D13 | Configurable salary/wage components, formulas and applicability | Versioned structures, statutory protections, historical accuracy |
| PAY-D14 | Configurable salary revisions, promotions and retroactive arrears | Approval/effective dates; supplementary arrears, no rewriting paid periods |
| PAY-D15 | Company-configurable payroll calculation exception handling | Unaffected employees may proceed; unresolved statutory dues tracked and protected |

### PAY-D15 operating interpretation

Flag missing punches, pending OT/leave, mid-month joining/separation and post-approval corrections. HR reviews and records evidence; configured approvals control exceptional treatment. An unresolved case should not automatically block every employee's payroll. **No exception may be used to evade a legal payment obligation or deadline.** Supplementary processing should preserve approved original records.

## 2. PAY-TAX-01 — provisional income-tax withholding review

**Business example:** Calculated monthly employee tax deduction Tk 20,000; employee requests Tk 10,000 and says they will settle the balance personally, subject to management approval.

**Required distinction:** (a) estimated/calculated tax; (b) employer's legally mandatory withholding; (c) employee-requested deduction; (d) legally authorized actual deduction; and (e) remittance/reconciliation.

**Provisional rule:** Record employee request, declaration and supporting evidence; route to HR/Finance and authorized review. **Management approval or an employee undertaking alone must not reduce a legally mandatory withholding amount.** Permit a lower amount only if a valid legal basis exists, such as applicable tax authority documentation or a legally permissible calculation adjustment, after verification. Preserve calculated amount, authorized deduction, difference, basis, approver and remittance reference. Bangladesh Income Tax Act 2023 section 86 and current NBR rules/guidance must be verified by qualified local tax/payroll advisers for the relevant tax year before finalizing the workflow. This document does **not** assert that a particular employee is eligible for reduced withholding.

**Status:** Provisional, awaiting compliance/legal review; not PAY-D16.

## 3. Alignment with Next-HRMS roadmap

**Current Phase 1 delivery focus (unchanged):** authorized electronic device punches (including factory workers, labourers and security), resilient ingestion, validation, shift and roster assignment/publication, attendance exception handling and **monthly attendance closing**, end-to-end integration and role-wise UAT. Manual attendance/import is exceptional fallback requiring reasons, evidence, authorization and audit. Maintain company isolation, role controls and immutable historical outcomes.

**Payroll requirements:** Keep PAY-D01–PAY-D15 as an agreed **future implementation backlog/requirements baseline**, not a declaration that these modules are built or tested. Before scheduling payroll implementation, map dependencies on attendance closing, OT approvals, leave, ELM, salary structures, company policies, finance payment reconciliation and legal review. Reconfirm Phase 1 versus Phase 2 allocation with Product Owner and team; do not silently expand the present Phase 1 sprint.

**Architecture principles:** multi-company isolation; company-configurable policy with mandatory legal controls; role/action-scoped authorization; effective-dated versioning; source-of-truth payroll calculations; separate liability/payment/allocation ledgers; immutable audit history; repeatable month-wise reconciliation; targeted UAT using representative garments sample data.

## 4. Review of Claude P1-ENV-AUDIT-01 (supplied read-only report)

### Reported/verified by Claude within its audit scope

- Laravel `php artisan serve` on `127.0.0.1:8000`; Vite React development server on `localhost:5174` with `strictPort`.
- Correct frontend configuration file: `frontend/vite.config.ts`; root `vite.config.js` is Laravel-related.
- Vite proxies `/api`, `/login`, `/company`, `/logout`, `/employees`, `/css` to Laravel; React handles `/`, `/session/*`, `/preview/*`.
- Login is a Laravel form via `/login`, after which the application normally lands at Laravel `/employees`, before entering React `/session/*`.
- Session file storage, host-only localhost cookie (cookies are not port-scoped), SameSite Lax, HTTP-only; signed-out `/api/*` returns 401.
- No configuration defect was identified that definitively blocks sign-in through port 5174. No login attempt, edits, restarts or credentials access were performed in this audit.

### Limits, risks and unresolved verification

- **Authenticated login/session persistence in Claude's browser was not proven.** 401 in a signed-out browser is expected, but it does not establish successful authenticated UAT. Earlier sign-in failures remain unexplained.
- Login throttle reported at five attempts/minute; throttling as the cause of earlier failures was **not verified**.
- Node `localhost` IPv6 resolution versus Laravel IPv4 bind is a **potential** proxy risk, not a confirmed current outage.
- SPA POST/PUT/PATCH/DELETE CSRF handling was **not inspected**; validate before claiming write flows work.
- Laravel `/` on port 8000 may lack built Vite manifest; this is separate from the recommended 5174 browser entry.
- Post-login landing on `/employees` is functional but differs visually from React; a React redirect is a **product behavior decision**, not an approved fix.

### Technical recommendation — proposed, not approved

1. Keep two development servers (Laravel + Vite) and **use `http://localhost:5174` as the documented browser entry point**. No production/UAT architecture change implied.
2. Consider changing each relevant Vite proxy target from `http://localhost:8000` to `http://127.0.0.1:8000` in `frontend/vite.config.ts` to avoid hostname resolution mismatch. This is a small proposed hardening change; **do not implement without approval**.
3. Later, when explicitly authorized, conduct a single controlled browser login and authenticated role-based UAT, then inspect CSRF write requests. Avoid repeated attempts that trigger throttling. Do not assert working login before successful verification.
4. Defer React-first post-login landing and one-server production packaging to separately approved design/deployment decisions.

## 5. Suggested owner/action matrix (planning only)

| Owner | Review item | Timing |
|---|---|---|
| Product Owner | Accept this checkpoint and retain scope boundaries | Now |
| HR/Payroll | Revalidate PAY-D01–PAY-D15 against operational examples | When payroll work is planned |
| Finance/Tax adviser | Review PAY-TAX-01, withholding/remittance rules and statutory deadlines | Before tax design/implementation |
| Engineering | Review 5174 proxy hardening, authentication and CSRF with smallest safe test | Only after authorization |
| QA/UAT | Validate role-wise attendance/roster/closing flows and later payroll scenarios | At approved milestones |

## 6. Combined Claude/Cursor handoff prompt — READ-ONLY until explicitly authorized

> **Project:** Next-HRMS (Laravel 13 + React/Vite + PostgreSQL). The current priority is Phase 1 attendance, shift/roster and monthly attendance closing. The payroll business discussion is closed at PAY-D01–PAY-D15, with PAY-TAX-01 provisional and requiring Bangladesh tax compliance review. Do not implement payroll or expand scope.
>
> **Context:** P1-ENV-AUDIT-01 reports Laravel on 127.0.0.1:8000, Vite on localhost:5174, and frontend proxy rules in `frontend/vite.config.ts`. It found no confirmed configuration blocker to 5174 login but did not verify authenticated login, persistent session or SPA write-request CSRF. A possible IPv4/IPv6 mismatch exists because proxy targets use `localhost:8000`; changing them to `127.0.0.1:8000` is proposed, **not approved**. Post-login `/employees` is a known Laravel landing page, not an approved React redirect change.
>
> **Your task NOW (read-only):** Review the attached requirements and audit findings against the current repository **only where necessary**, identify any discrepancies, list minimal file-scoped candidate fixes and targeted verification steps, and report blockers and approval decisions. Do not modify files, run migrations, alter databases, start/restart services, attempt login, access credentials, execute Git operations, or change UAT/production. Preserve all uncommitted work. Avoid broad scans, full test suites and repeated retries.
>
> **Output:** (1) verified facts vs assumptions; (2) prioritized blockers/risks; (3) smallest proposed fix and exact files; (4) targeted test/UAT plan; (5) explicit approval requests. Wait for Product Owner approval before any implementation.

## 7. Release/checkpoint governance

- This file is a **planning artifact**, not evidence of a shipped release, completed UAT or approved code change.
- Keep stable UAT URL; display the exact release version on login and after login for every actual release; preserve role-wise UAT route documentation in release packages.
- No unapproved Git, PostgreSQL migration, environment change, credentials test, UAT/production deployment or server operation.
- Revisit this checkpoint at the next agreed development maturity milestone and record changed decisions with a dated change log.

**Checkpoint:** PAY-D01–PAY-D15 confirmed; PAY-TAX-01 provisional; P1-ENV-AUDIT-01 reviewed with open verification items; implementation paused.
