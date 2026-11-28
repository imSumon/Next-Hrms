import { useCallback, useEffect, useRef, useState, type ChangeEvent } from 'react';
import { Checkbox, Input, Modal, Table, Tag } from 'antd';
import { FormAlert } from '../components/FormAlert';
import { RealSessionLinks } from '../components/RealSessionLinks';
import { SessionLogoutButton, SessionLogoutError, SignedOutScreen, useSessionLogout } from '../components/SessionLogout';
import { fetchEmployeeDirectory } from '../lib/employeeDirectoryApi';
import {
  approvalMessages,
  approveDecisionFile,
  fetchApprovals,
  previewDecisionFile,
  readDecisionFile,
  revokeApproval,
  type ApiResult,
  type ApprovalList,
  type ApprovalRow,
  type ApprovalStatus,
  type DecisionFile,
  type Preview,
  type PreviewRow,
} from '../lib/initialDepartmentApprovalApi';

const WARNING = 'You are approving this exact decision file. Rows requiring HR confirmation remain excluded unless explicitly included in the file. Approval does not import employee assignments.';

const statusColor: Record<ApprovalStatus, string> = { active: 'green', expired: 'default', revoked: 'red', applied: 'blue', invalid: 'magenta' };

const outcomeColor: Record<PreviewRow['outcome'], string> = { create: 'green', match: 'blue', excluded: 'default', conflict: 'red' };

export function RealSessionInitialDepartmentApprovalsPage() {
  const logout = useSessionLogout();

  useEffect(() => {
    document.title = 'Initial department approvals — Universal HRMS';
  }, []);

  if (logout.state === 'signed_out') {
    return <SignedOutScreen />;
  }

  return (
    <div className="min-h-screen bg-[#fafaf9] text-stone-900">
      <header className="border-b border-stone-200 bg-white">
        <div className="mx-auto flex w-full max-w-6xl flex-wrap items-center gap-3 px-4 py-4">
          <p className="text-lg font-semibold text-[#111827]">Universal HRMS</p>
          <p className="rounded-full bg-stone-900 px-2 py-1 text-xs font-semibold uppercase tracking-wide text-white">Laravel session</p>
          <RealSessionLinks label="Initial department approval navigation">
            <a className="font-semibold text-indigo-700" href="/company">Company</a>
            <SessionLogoutButton logout={logout} />
          </RealSessionLinks>
        </div>
      </header>
      <main className="mx-auto w-full max-w-6xl space-y-8 px-4 py-8">
        <SessionLogoutError logout={logout} />
        <ApprovalWorkspace />
      </main>
    </div>
  );
}

function ApprovalWorkspace() {
  const [list, setList] = useState<ApiResult<ApprovalList> | null>(null);
  const [companyName, setCompanyName] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const reload = useCallback(async (signal?: AbortSignal) => {
    const result = await fetchApprovals(signal);
    if (result.status !== 'aborted') {
      setList(result);
    }
  }, []);

  useEffect(() => {
    const controller = new AbortController();
    void reload(controller.signal);
    // Display only: the company name of the session company. The approval APIs use the session company themselves.
    void fetchEmployeeDirectory('', 1, controller.signal).then((result) => {
      if (result.status === 'ok') {
        setCompanyName(result.page.company_name);
      }
    });
    return () => controller.abort();
  }, [reload]);

  if (list === null) {
    return <p className="text-stone-600">Loading initial department approvals.</p>;
  }
  if (list.status !== 'ok') {
    const message = list.status === 'unauthenticated' ? approvalMessages.unauthenticated : list.status === 'aborted' ? approvalMessages.error : list.message;
    return (
      <section className="rounded-xl border border-stone-200 bg-white p-6">
        <h1 className="text-xl font-semibold">{message}</h1>
        {list.status === 'unauthenticated' ? <p className="mt-3"><a className="font-semibold text-indigo-700" href="/login">Open Laravel login</a></p> : null}
      </section>
    );
  }

  const company = companyName ?? list.body.company_id;

  return (
    <>
      <section>
        <h1 className="text-2xl font-semibold">Initial department approvals</h1>
        <p className="mt-1 text-sm text-stone-600">
          Company: <span className="font-semibold">{company}</span>. Approve the exact HR decision file for the initial department mapping. Approving records an
          approval only; importing employee assignments is a separate, separately authorized step that must be performed by another user.
        </p>
      </section>
      {notice ? <p role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-950">{notice}</p> : null}
      <ApprovalForm company={company} onApproved={(message) => { setNotice(message); void reload(); }} />
      <ApprovalHistory rows={list.body.data} onRevoked={(message) => { setNotice(message); void reload(); }} />
    </>
  );
}

function ApprovalForm({ company, onApproved }: { company: string; onApproved: (message: string) => void }) {
  const [file, setFile] = useState<DecisionFile | null>(null);
  const [errors, setErrors] = useState<string[]>([]);
  // The preview is stored with the exact text it was computed for; approval submits that text only.
  const [previewed, setPreviewed] = useState<{ text: string; preview: Preview } | null>(null);
  const [busy, setBusy] = useState(false);
  const [days, setDays] = useState(7);
  const [confirming, setConfirming] = useState(false);
  const [confirmed, setConfirmed] = useState(false);
  const [inputKey, setInputKey] = useState(0);
  // Incremented whenever the selection changes; a preview answer for an older id is ignored.
  const requestId = useRef(0);
  // Synchronous guard: a second click before React re-renders cannot start another request.
  const inFlight = useRef(false);

  const preview = previewed?.preview ?? null;
  const matchesSelection = previewed !== null && file !== null && previewed.text === file.text;
  const canApprove = matchesSelection && previewed.preview.approvable && !busy;

  async function choose(event: ChangeEvent<HTMLInputElement>) {
    const input = event.target;
    if (inFlight.current) {
      return;
    }
    requestId.current += 1;
    setPreviewed(null);
    setFile(null);
    setErrors([]);
    setConfirming(false);
    setConfirmed(false);
    const selected = input.files?.[0];
    if (!selected) {
      return;
    }
    const id = requestId.current;
    const read = await readDecisionFile(selected);
    // Cleared after reading so choosing the same file again reads it afresh; the bytes already read are untouched.
    input.value = '';
    if (id !== requestId.current) {
      return;
    }
    if (!read.ok) {
      setErrors([read.message]);
      return;
    }
    setFile(read.file);
  }

  async function runPreview() {
    if (!file || inFlight.current) {
      return;
    }
    inFlight.current = true;
    const id = requestId.current;
    const text = file.text;
    setBusy(true);
    setErrors([]);
    setPreviewed(null);
    try {
      const result = await previewDecisionFile(text);
      if (id !== requestId.current) {
        return;
      }
      if (result.status === 'ok') {
        setPreviewed({ text, preview: result.body });
      } else if (result.status === 'invalid') {
        setErrors([result.message]);
        setPreviewed(result.preview ? { text, preview: result.preview } : null);
      } else if (result.status === 'unauthenticated') {
        setErrors([approvalMessages.unauthenticated]);
      } else if (result.status !== 'aborted') {
        setErrors([result.message]);
      }
    } finally {
      inFlight.current = false;
      setBusy(false);
    }
  }

  function expiresAt(): string {
    // A few minutes short of the chosen days, so the backend's 30-day maximum is never crossed in transit.
    return new Date(Date.now() + days * 86_400_000 - 5 * 60_000).toISOString();
  }

  async function approve() {
    if (previewed === null || !canApprove || !confirmed || inFlight.current) {
      return;
    }
    inFlight.current = true;
    const { text, preview: approvedPreview } = previewed;
    setBusy(true);
    try {
      const result = await approveDecisionFile(text, expiresAt());
      setConfirming(false);
      setConfirmed(false);
      if (result.status === 'ok') {
        requestId.current += 1;
        setFile(null);
        setPreviewed(null);
        setInputKey((key) => key + 1);
        const mismatch = result.body.artifact_sha256 !== approvedPreview.artifact_sha256 ? ' Warning: the recorded SHA-256 differs from the previewed one; revoke this approval.' : '';
        onApproved(`Approval ${result.body.approval_id} recorded for cut-over ${result.body.cutover_date} (SHA-256 ${result.body.artifact_sha256}). Nothing was imported.${mismatch}`);
        return;
      }
      if (result.status === 'invalid') {
        setErrors([result.message]);
      } else if (result.status === 'unauthenticated') {
        setErrors([approvalMessages.unauthenticated]);
      } else if (result.status !== 'aborted') {
        setErrors([result.message]);
      }
    } finally {
      inFlight.current = false;
      setBusy(false);
    }
  }

  return (
    <section className="space-y-4 rounded-xl border border-stone-200 bg-white p-6">
      <h2 className="text-lg font-semibold">1. Select and preview the HR decision file</h2>
      <p className="text-sm text-stone-600">The file is sent exactly as saved (UTF-8 without BOM). It is not reformatted. The SHA-256 shown is computed by the server and is the approval fingerprint.</p>
      <div className="flex flex-wrap items-end gap-3">
        <label className="text-sm">
          <span className="font-semibold text-stone-600">Decision file (.json)</span>
          <input key={inputKey} className="mt-1 block text-sm" type="file" accept=".json,application/json" disabled={busy} onChange={(event) => void choose(event)} />
        </label>
        <button type="button" className="rounded-lg bg-stone-900 px-4 py-2 text-sm font-semibold text-white disabled:opacity-40" disabled={!file || busy} onClick={() => void runPreview()}>
          {busy && !preview ? 'Checking…' : 'Preview'}
        </button>
        {file ? <span className="text-xs text-stone-500">{file.name}, {file.bytes.toLocaleString()} bytes</span> : null}
      </div>
      <FormAlert errors={errors} />
      {preview ? (
        <>
          <PreviewPanel company={company} preview={preview} />
          <div className="flex flex-wrap items-end gap-3 border-t border-stone-200 pt-4">
            <label className="text-sm">
              <span className="font-semibold text-stone-600">Approval valid for (days)</span>
              <select className="mt-1 block rounded-lg border border-stone-300 px-3 py-2" value={days} onChange={(event) => setDays(Number(event.target.value))}>
                {Array.from({ length: 30 }, (_, index) => index + 1).map((value) => <option key={value} value={value}>{value}</option>)}
              </select>
            </label>
            <button type="button" className="rounded-lg bg-indigo-700 px-4 py-2 text-sm font-semibold text-white disabled:opacity-40" disabled={!canApprove} onClick={() => setConfirming(true)}>
              Approve this file…
            </button>
            {preview.approvable && !matchesSelection ? <span className="text-sm font-semibold text-red-700">The selected file differs from the previewed file. Preview it again.</span> : null}
            {!preview.approvable ? <span className="text-sm font-semibold text-red-700">Approval is disabled: the plan has {preview.summary.conflict} conflict(s). Resolve them first.</span> : null}
          </div>
        </>
      ) : null}
      <Modal
        open={confirming && matchesSelection}
        title="Confirm approval of the HR decision file"
        okText="Record approval"
        cancelText="Cancel"
        confirmLoading={busy}
        okButtonProps={{ disabled: !confirmed || !preview?.approvable }}
        onOk={() => void approve()}
        onCancel={() => { if (!inFlight.current) { setConfirming(false); setConfirmed(false); } }}
        width={640}
      >
        {preview ? (
          <div className="space-y-3 text-sm">
            <dl className="grid grid-cols-[max-content_1fr] gap-x-4 gap-y-1">
              <dt className="font-semibold text-stone-600">Company</dt><dd>{company}</dd>
              <dt className="font-semibold text-stone-600">Cut-over date</dt><dd>{preview.cutover_date}</dd>
              <dt className="font-semibold text-stone-600">SHA-256</dt><dd className="break-all font-mono text-xs">{preview.artifact_sha256}</dd>
              <dt className="font-semibold text-stone-600">Planned creates</dt><dd>{preview.summary.create}</dd>
              <dt className="font-semibold text-stone-600">Excluded</dt><dd>{preview.summary.excluded}</dd>
              <dt className="font-semibold text-stone-600">HR confirmation required</dt><dd>{preview.summary.hr_confirmation_required} (stay excluded)</dd>
              <dt className="font-semibold text-stone-600">Expires</dt><dd>{new Date(Date.now() + days * 86_400_000 - 5 * 60_000).toLocaleString()} ({days} day{days === 1 ? '' : 's'})</dd>
            </dl>
            <p className="rounded-lg border border-amber-300 bg-amber-50 p-3 font-semibold text-amber-950">{WARNING}</p>
            <Checkbox checked={confirmed} onChange={(event) => setConfirmed(event.target.checked)}>I have reviewed the preview and approve this exact file.</Checkbox>
          </div>
        ) : null}
      </Modal>
    </section>
  );
}

function PreviewPanel({ company, preview }: { company: string; preview: Preview }) {
  const summary = preview.summary;
  const tiles: [string, number, string][] = [
    ['Decisions in file', preview.decisions, 'text-stone-900'],
    ['Create', summary.create, 'text-emerald-700'],
    ['Match (already recorded)', summary.match, 'text-sky-700'],
    ['Excluded', summary.excluded, 'text-stone-700'],
    ['Conflict', summary.conflict, summary.conflict > 0 ? 'text-red-700' : 'text-stone-700'],
    ['HR confirmation required', summary.hr_confirmation_required, summary.hr_confirmation_required > 0 ? 'text-amber-700' : 'text-stone-700'],
  ];

  return (
    <div className="space-y-4">
      <dl className="grid grid-cols-[max-content_1fr] gap-x-4 gap-y-1 text-sm">
        <dt className="font-semibold text-stone-600">Company</dt><dd>{company}</dd>
        <dt className="font-semibold text-stone-600">Cut-over date</dt><dd>{preview.cutover_date}</dd>
        <dt className="font-semibold text-stone-600">SHA-256 (server)</dt><dd className="break-all font-mono text-xs">{preview.artifact_sha256}</dd>
      </dl>
      <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
        {tiles.map(([label, value, color]) => (
          <div key={label} className="rounded-lg border border-stone-200 p-3">
            <p className="text-xs font-semibold text-stone-500">{label}</p>
            <p className={`text-2xl font-semibold ${color}`}>{value}</p>
          </div>
        ))}
      </div>
      {Object.keys(summary.by_reason).length > 0 ? (
        <p className="text-xs text-stone-600">Reasons: {Object.entries(summary.by_reason).map(([reason, count]) => `${reason} ${count}`).join(' · ')}</p>
      ) : null}
      <Table<PreviewRow>
        size="small"
        rowKey="employee_source_key"
        dataSource={preview.rows}
        pagination={{ defaultPageSize: 20, showSizeChanger: true, pageSizeOptions: [20, 50, 100], showTotal: (total) => `${total} employees` }}
        scroll={{ x: true }}
        columns={[
          { title: 'Employee', key: 'employee', render: (_, row) => <span><span className="font-mono text-xs">{row.employee_code ?? row.employee_source_key}</span> {row.display_name ?? ''}</span> },
          { title: 'Legacy department', dataIndex: 'legacy_department_key', render: (value: string | null) => value ?? '—' },
          { title: 'Proposed department', dataIndex: 'proposed_department_name', render: (value: string | null) => value ?? '—' },
          { title: 'Decision', dataIndex: 'decision', render: (value: PreviewRow['decision']) => value ?? 'none' },
          {
            title: 'Outcome',
            dataIndex: 'outcome',
            filters: (['create', 'match', 'excluded', 'conflict'] as const).map((value) => ({ text: value, value })),
            onFilter: (value, row) => row.outcome === value,
            render: (value: PreviewRow['outcome']) => <Tag color={outcomeColor[value]}>{value}</Tag>,
          },
          { title: 'Reason', dataIndex: 'reason', render: (value: string | null) => value ?? '—' },
          {
            title: 'HR confirmation',
            key: 'hr',
            filters: [{ text: 'Unresolved', value: 'unresolved' }, { text: 'Included by HR decision', value: 'included' }],
            onFilter: (value, row) => hrState(row) === value,
            render: (_, row) => {
              const state = hrState(row);
              if (state === 'unresolved') {
                return <Tag color="orange">Unresolved: stays excluded</Tag>;
              }
              if (state === 'included') {
                return <Tag color="green">Included by HR decision</Tag>;
              }
              return row.requires_hr_confirmation ? <Tag>Required</Tag> : '—';
            },
          },
        ]}
      />
    </div>
  );
}

function hrState(row: PreviewRow): 'unresolved' | 'included' | 'none' {
  if (row.reason === 'hr_confirmation_required') {
    return 'unresolved';
  }
  if (row.requires_hr_confirmation && row.decision === 'include') {
    return 'included';
  }
  return 'none';
}

function ApprovalHistory({ rows, onRevoked }: { rows: ApprovalRow[]; onRevoked: (message: string) => void }) {
  const [target, setTarget] = useState<ApprovalRow | null>(null);
  const [reason, setReason] = useState('');
  const [confirmed, setConfirmed] = useState(false);
  const [busy, setBusy] = useState(false);
  const [errors, setErrors] = useState<string[]>([]);
  // Synchronous guard against a double click sending two revocations.
  const inFlight = useRef(false);

  function close() {
    setTarget(null);
    setReason('');
    setConfirmed(false);
    setErrors([]);
  }

  async function revoke() {
    if (!target || reason.trim() === '' || !confirmed || inFlight.current) {
      return;
    }
    inFlight.current = true;
    const id = target.approval_id;
    setBusy(true);
    try {
      const result = await revokeApproval(id, reason.trim());
      if (result.status === 'ok') {
        close();
        onRevoked(`Approval ${id} revoked. It can no longer be used for an import.`);
        return;
      }
      setErrors([result.status === 'unauthenticated' ? approvalMessages.unauthenticated : result.status === 'aborted' ? approvalMessages.saveError : result.message]);
    } finally {
      inFlight.current = false;
      setBusy(false);
    }
  }

  return (
    <section className="space-y-4 rounded-xl border border-stone-200 bg-white p-6">
      <h2 className="text-lg font-semibold">2. Approval history</h2>
      <Table<ApprovalRow>
        size="small"
        rowKey="approval_id"
        dataSource={rows}
        pagination={{ defaultPageSize: 10, hideOnSinglePage: true }}
        scroll={{ x: true }}
        locale={{ emptyText: 'No approvals have been recorded for this company.' }}
        columns={[
          { title: 'Approval ID', dataIndex: 'approval_id', render: (value: string) => <span className="font-mono text-xs">{value}</span> },
          {
            title: 'Status',
            dataIndex: 'status',
            render: (value: ApprovalStatus, row) => (
              <div className="space-y-1">
                <Tag color={statusColor[value]}>{value}</Tag>
                {!row.approver_still_authorized && value !== 'applied' && value !== 'revoked' ? <p className="text-xs font-semibold text-red-700">Authorization no longer valid.</p> : null}
                {row.revocation_reason ? <p className="text-xs text-stone-600">Reason: {row.revocation_reason}</p> : null}
              </div>
            ),
          },
          { title: 'Cut-over', dataIndex: 'cutover_date', render: (value: string | null) => value ?? '—' },
          { title: 'Approver', key: 'approver', render: (_, row) => row.approver_name ?? row.approver_user_id ?? '—' },
          { title: 'Approved', dataIndex: 'approved_at', render: (value: string | null) => formatTime(value) },
          { title: 'Expires', dataIndex: 'expires_at', render: (value: string | null) => formatTime(value) },
          { title: 'SHA-256', dataIndex: 'artifact_sha256', render: (value: string | null) => (value ? <span className="font-mono text-xs" title={value}>{value.slice(0, 12)}…</span> : '—') },
          { title: 'Planned creates', dataIndex: 'planned_creates', render: (value: number | null) => value ?? '—' },
          {
            title: '',
            key: 'actions',
            render: (_, row) => (canRevoke(row.status)
              ? <button type="button" className="text-sm font-semibold text-red-700" onClick={() => setTarget(row)}>Revoke…</button>
              : null),
          },
        ]}
      />
      <Modal
        open={target !== null}
        title="Revoke approval"
        okText="Revoke approval"
        okButtonProps={{ danger: true, disabled: reason.trim() === '' || !confirmed }}
        confirmLoading={busy}
        cancelText="Cancel"
        onOk={() => void revoke()}
        onCancel={() => { if (!inFlight.current) { close(); } }}
      >
        {target ? (
          <div className="space-y-3 text-sm">
            <p>Approval <span className="font-mono text-xs">{target.approval_id}</span> for cut-over {target.cutover_date ?? '—'} will be revoked and can no longer be used for an import. The revocation is audited and cannot be undone.</p>
            <label className="block">
              <span className="font-semibold text-stone-600">Reason (required)</span>
              <Input.TextArea className="mt-1" rows={3} maxLength={1000} value={reason} onChange={(event) => setReason(event.target.value)} />
            </label>
            <Checkbox checked={confirmed} onChange={(event) => setConfirmed(event.target.checked)}>I confirm this revocation.</Checkbox>
            <FormAlert errors={errors} />
          </div>
        ) : null}
      </Modal>
    </section>
  );
}

/** The backend refuses unknown, inconsistent or already revoked approvals; applied ones are final, so only these are offered. */
function canRevoke(status: ApprovalStatus): boolean {
  return status === 'active' || status === 'expired';
}

function formatTime(value: string | null): string {
  if (!value) {
    return '—';
  }
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? value : date.toLocaleString();
}
