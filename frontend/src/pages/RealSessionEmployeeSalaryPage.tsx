import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { DeleteOutlined, PlusOutlined, ReloadOutlined } from '@ant-design/icons';
import { Alert, App as AntApp, Button, Card, Descriptions, Empty, Input, Modal, Select, Space, Table, Tag, Typography } from 'antd';
import type { TableColumnsType } from 'antd';
import { DateField } from '../components/DateField';
import { FormAlert } from '../components/FormAlert';
import { ShiftRosterLayout } from '../components/ShiftRosterLayout';
import { formatDate } from '../lib/dateFormat';
import { fetchEmployeeProfile, type EmployeeProfile, type ProfileEpisode } from '../lib/employeeProfileApi';
import { searchEmployees } from '../lib/leaveApi';
import {
  amountPattern,
  assignSalary,
  expectedFrom,
  fetchSalaryHistory,
  fetchSalaryValidOn,
  formatMinor,
  reactivateSalary,
  toMinor,
  voidSalary,
  type AssignmentLine,
  type AssignmentResult,
  type AssignmentState,
  type ExpectedLatest,
  type SalaryAssignment,
  type SalaryHistory,
  type SalaryValidity,
} from '../lib/salaryAssignmentApi';
import { fetchSalaryHeads, fetchSubcategories, mainCategoryLabels, type SalaryHead, type Subcategory } from '../lib/salaryStructureApi';

/**
 * PAY-M1c-2: Employee Salary (Payroll Management). One employee at a time:
 * employment episodes, salary history, assignment validity on a date, new
 * assignment or revision with review, void and explicit reactivation. Every
 * change is based on the history version and state the user loaded (D-C03B);
 * a 409 is shown with an explicit reload and is never retried. Totals are
 * recurring salary from exact integer minor units, not payable salary.
 */
export function RealSessionEmployeeSalaryPage() {
  return (
    <ShiftRosterLayout title="Employee Salary">
      <EmployeeSalaryWorkspace />
    </ShiftRosterLayout>
  );
}

type Structure = { heads: SalaryHead[]; subcategories: Subcategory[] };

type EmployeeData =
  | { status: 'idle' }
  | { status: 'loading' }
  | { status: 'ready'; profile: EmployeeProfile; history: SalaryHistory }
  | { status: 'failed'; message: string };

type Totals = { earnings: bigint; deductions: bigint; net: bigint };

const stateColors: Record<AssignmentState, string> = { current: 'green', closed: 'default', voided: 'red' };
const stateLabels: Record<AssignmentState, string> = { current: 'Current', closed: 'Closed', voided: 'Voided' };

function failureMessage(result: AssignmentResult<unknown> | { status: string; message?: string }): string {
  return 'message' in result && typeof result.message === 'string' ? result.message : 'The salary information could not be loaded. Try again.';
}

function totalsOf(lines: AssignmentLine[], heads: Map<string, SalaryHead>): Totals {
  let earnings = 0n;
  let deductions = 0n;
  for (const line of lines) {
    const minor = toMinor(line.monthly_amount) ?? 0n;
    if (heads.get(line.pay_component_id)?.kind === 'deduction') {
      deductions += minor;
    } else {
      earnings += minor;
    }
  }
  return { earnings, deductions, net: earnings - deductions };
}

function headLabel(id: string, heads: Map<string, SalaryHead>): string {
  const head = heads.get(id);
  return head ? `${head.code} — ${head.name}` : 'Unknown salary head';
}

function episodeLabel(episode: ProfileEpisode | undefined): string {
  if (!episode) {
    return 'Unknown episode';
  }
  return `From ${formatDate(episode.joining_date)}${episode.last_working_date ? ` to ${formatDate(episode.last_working_date)}` : ''} (${episode.episode_status})`;
}

function describeErrors(errors: Record<string, string[]>): string[] {
  return Object.entries(errors).flatMap(([key, messages]) => {
    const line = key.match(/^lines\.(\d+)/);
    const prefix = line ? `Line ${Number(line[1]) + 1}: ` : '';
    return messages.map((message) => prefix + message);
  });
}

function dayAfter(iso: string): string {
  const [year, month, day] = iso.split('-').map(Number);
  return new Date(Date.UTC(year, month - 1, day + 1)).toISOString().slice(0, 10);
}

function latestLive(history: SalaryHistory): SalaryAssignment | undefined {
  return history.versions.filter((row) => row.state !== 'voided').at(-1);
}

/** The restoration the backend allows, if any: latest voided, source the last non-voided version, closed, same episode. */
function restorationSource(history: SalaryHistory): SalaryAssignment | undefined {
  const latest = history.versions.at(-1);
  const source = latestLive(history);
  if (!latest || latest.state !== 'voided' || !source || source.state !== 'closed' || source.employment_episode_id !== latest.employment_episode_id) {
    return undefined;
  }
  return source;
}

function EmployeeSalaryWorkspace() {
  const [structure, setStructure] = useState<{ status: 'loading' } | { status: 'ready'; value: Structure } | { status: 'failed'; message: string }>({ status: 'loading' });
  const [employeeId, setEmployeeId] = useState<string | undefined>();
  const [data, setData] = useState<EmployeeData>({ status: 'idle' });
  const [historyStale, setHistoryStale] = useState(false);
  const token = useRef(0);
  const controller = useRef<AbortController | null>(null);

  useEffect(() => {
    const abort = new AbortController();
    void Promise.all([fetchSalaryHeads(abort.signal), fetchSubcategories(abort.signal)]).then(([heads, subcategories]) => {
      if (abort.signal.aborted) {
        return;
      }
      if (heads.status !== 'ok') {
        setStructure({ status: 'failed', message: heads.status === 'aborted' ? '' : failureMessage(heads) });
      } else if (subcategories.status !== 'ok') {
        setStructure({ status: 'failed', message: subcategories.status === 'aborted' ? '' : failureMessage(subcategories) });
      } else {
        setStructure({ status: 'ready', value: { heads: heads.body.heads, subcategories: subcategories.body } });
      }
    });
    return () => abort.abort();
  }, []);

  /** Loads one employee; a newer selection always wins (older responses are ignored). */
  const loadEmployee = useCallback(async (id: string | undefined) => {
    token.current += 1;
    const mine = token.current;
    controller.current?.abort();
    setEmployeeId(id);
    setHistoryStale(false);
    if (!id) {
      setData({ status: 'idle' });
      return;
    }
    const abort = new AbortController();
    controller.current = abort;
    setData({ status: 'loading' });
    const [profile, history] = await Promise.all([fetchEmployeeProfile(id, abort.signal), fetchSalaryHistory(id, abort.signal)]);
    if (mine !== token.current || profile.status === 'aborted' || history.status === 'aborted') {
      return;
    }
    if (profile.status !== 'ok') {
      setData({ status: 'failed', message: profile.status === 'not_found' ? 'This employee is not available in the active company.' : failureMessage(profile) });
    } else if (history.status !== 'ok') {
      setData({ status: 'failed', message: failureMessage(history) });
    } else {
      setData({ status: 'ready', profile: profile.profile, history: history.body });
    }
  }, []);

  /** Reloads only the salary history of the selected employee; an open draft keeps its own concurrency pair. */
  const reloadHistory = useCallback(async () => {
    if (!employeeId || data.status !== 'ready') {
      return;
    }
    const mine = token.current;
    const result = await fetchSalaryHistory(employeeId);
    if (mine !== token.current || result.status === 'aborted') {
      return;
    }
    if (result.status === 'ok') {
      setData({ status: 'ready', profile: data.profile, history: result.body });
      setHistoryStale(false);
    } else {
      setHistoryStale(true);
    }
  }, [employeeId, data]);

  useEffect(() => () => controller.current?.abort(), []);

  // PAY-M1c-3B-UI: ?employee_id= (from Salary Assignment Status) preselects that employee through the same
  // company-scoped loader; an invalid ID is refused here and an unknown or foreign one by the backend. The picker
  // keeps the parameter in step, so a later selection is never replaced by the linked one.
  const [params, setParams] = useSearchParams();
  const [badLink, setBadLink] = useState(false);
  const linkedEmployee = params.get('employee_id');
  useEffect(() => {
    if (linkedEmployee === null || linkedEmployee === employeeId) {
      return;
    }
    if (/^[0-9ABCDEFGHJKMNPQRSTVWXYZ]{26}$/.test(linkedEmployee)) {
      setBadLink(false);
      void loadEmployee(linkedEmployee);
    } else {
      setBadLink(true);
    }
  }, [linkedEmployee, employeeId, loadEmployee]);

  function selectEmployee(id: string | undefined) {
    setBadLink(false);
    setParams(id ? { employee_id: id } : {}, { replace: true });
    void loadEmployee(id);
  }

  if (structure.status === 'loading') {
    return <Card loading aria-busy="true" />;
  }
  if (structure.status === 'failed') {
    return <Alert type="error" showIcon message={structure.message || 'The salary setup could not be loaded.'} />;
  }

  return (
    <Space direction="vertical" size="large" className="w-full">
      <Typography.Paragraph className="mb-0 max-w-3xl text-stone-600">
        Payroll Management · Assign and revise an employee&apos;s recurring salary, review the history, and void or restore a version.
        History is never edited; every change creates a new audited version.
      </Typography.Paragraph>
      <Card size="small">
        <Space wrap>
          <Typography.Text strong>Employee</Typography.Text>
          <EmployeePicker
            value={employeeId}
            selectedLabel={data.status === 'ready' ? `${data.profile.employee_code} — ${data.profile.display_name}` : undefined}
            onChange={selectEmployee}
          />
        </Space>
      </Card>
      {badLink ? <Alert type="warning" showIcon message="The employee link is not valid. Search for the employee instead." /> : null}
      {data.status === 'idle' ? <Empty description="Search for an employee to see their salary." /> : null}
      {data.status === 'loading' ? <Card loading aria-busy="true" /> : null}
      {data.status === 'failed' ? <Alert type="error" showIcon message={data.message} /> : null}
      {data.status === 'ready' ? (
        <EmployeeSalaryView
          key={data.profile.id}
          profile={data.profile}
          history={data.history}
          structure={structure.value}
          historyStale={historyStale}
          reloadHistory={reloadHistory}
        />
      ) : null}
    </Space>
  );
}

function EmployeePicker({ value, selectedLabel, onChange }: { value?: string; selectedLabel?: string; onChange: (id: string | undefined) => void }) {
  const [options, setOptions] = useState<{ value: string; label: string }[]>([]);
  const [searching, setSearching] = useState(false);
  const controller = useRef<AbortController | null>(null);

  async function search(query: string) {
    controller.current?.abort();
    if (query.trim().length < 1) {
      return;
    }
    const abort = new AbortController();
    controller.current = abort;
    setSearching(true);
    const result = await searchEmployees(query.trim(), abort.signal);
    if (abort.signal.aborted) {
      return;
    }
    setSearching(false);
    setOptions(result.status === 'ok' ? result.body.data.map((row) => ({ value: row.id, label: `${row.employee_code} — ${row.display_name}` })) : []);
  }

  return (
    <Select
      showSearch
      allowClear
      filterOption={false}
      className="min-w-80"
      placeholder="Search by employee code or name"
      aria-label="Employee"
      loading={searching}
      value={value}
      // A linked employee is not in the search results yet; show their code and name instead of the raw ID.
      options={value && selectedLabel && !options.some((option) => option.value === value) ? [{ value, label: selectedLabel }, ...options] : options}
      notFoundContent={searching ? 'Searching…' : 'Type to search'}
      onSearch={(query) => void search(query)}
      onChange={onChange}
    />
  );
}

function EmployeeSalaryView({ profile, history, structure, historyStale, reloadHistory }: {
  profile: EmployeeProfile;
  history: SalaryHistory;
  structure: Structure;
  historyStale: boolean;
  reloadHistory: () => Promise<void>;
}) {
  const heads = useMemo(() => new Map(structure.heads.map((head) => [head.id, head])), [structure.heads]);
  const episodes = useMemo(() => new Map(profile.episodes.map((episode) => [episode.id, episode])), [profile.episodes]);
  const current = history.versions.find((row) => row.state === 'current');
  const currentTotals = current ? totalsOf(current.lines, heads) : null;

  return (
    <Space direction="vertical" size="large" className="w-full">
      <Card title={`${profile.employee_code} — ${profile.display_name}`} size="small">
        <Descriptions size="small" column={{ xs: 1, md: 3 }}>
          <Descriptions.Item label="Latest salary version">
            {history.latest_version === null || history.latest_state === null ? 'No salary yet' : <span>v{history.latest_version} <Tag color={stateColors[history.latest_state]}>{stateLabels[history.latest_state]}</Tag></span>}
          </Descriptions.Item>
          <Descriptions.Item label="Current version">{current ? `v${current.version} from ${formatDate(current.effective_from_inclusive)}` : 'None'}</Descriptions.Item>
          <Descriptions.Item label="Recurring salary (current)">
            {currentTotals ? `Earnings ${formatMinor(currentTotals.earnings)} · Deductions ${formatMinor(currentTotals.deductions)} · Net recurring ${formatMinor(currentTotals.net)} ${current?.currency ?? ''}` : '—'}
          </Descriptions.Item>
        </Descriptions>
        <Typography.Text strong>Employment episodes</Typography.Text>
        <Table<ProfileEpisode>
          className="mt-2"
          size="small"
          rowKey="id"
          pagination={false}
          dataSource={profile.episodes}
          locale={{ emptyText: 'No employment episodes. A salary needs an employment episode.' }}
          columns={[
            { title: 'Joining date', dataIndex: 'joining_date', render: (value: string) => formatDate(value) },
            { title: 'Last working date', dataIndex: 'last_working_date', render: (value: string | null) => (value ? formatDate(value) : '—') },
            { title: 'Status', dataIndex: 'episode_status', render: (value: string) => <Tag>{value}</Tag> },
          ]}
        />
      </Card>
      {historyStale ? <Alert type="warning" showIcon message="The salary history could not be reloaded." action={<Button onClick={() => void reloadHistory()}>Try again</Button>} /> : null}
      <ValidityCheck employeeId={profile.id} heads={heads} />
      <SalaryDraft profile={profile} history={history} structure={structure} heads={heads} episodes={episodes} reloadHistory={reloadHistory} />
      <HistoryTable history={history} heads={heads} episodes={episodes} employeeId={profile.id} reloadHistory={reloadHistory} />
    </Space>
  );
}

// ---------------------------------------------------------------------------------------------- Validity on a date

function ValidityCheck({ employeeId, heads }: { employeeId: string; heads: Map<string, SalaryHead> }) {
  const [date, setDate] = useState<string | null>(null);
  const [result, setResult] = useState<{ status: 'ok'; value: SalaryValidity } | { status: 'failed'; message: string } | null>(null);
  const [pending, setPending] = useState(false);

  async function check() {
    if (!date || pending) {
      return;
    }
    setPending(true);
    const response = await fetchSalaryValidOn(employeeId, date);
    setPending(false);
    if (response.status === 'ok') {
      setResult({ status: 'ok', value: response.body });
    } else if (response.status === 'invalid') {
      setResult({ status: 'failed', message: describeErrors(response.errors).join(' ') });
    } else if (response.status !== 'aborted') {
      setResult({ status: 'failed', message: response.message });
    }
  }

  const assignment = result?.status === 'ok' ? result.value.assignment : null;
  const totals = assignment ? totalsOf(assignment.lines, heads) : null;

  return (
    <Card size="small" title="Salary valid on a date">
      <Space wrap>
        <DateField value={date} onChange={(value) => { setDate(value); setResult(null); }} aria-label="Date to check" />
        <Button onClick={() => void check()} loading={pending} disabled={!date}>Check</Button>
      </Space>
      <Typography.Paragraph type="secondary" className="mb-2 mt-2">
        Assignment validity only. Employment, attendance and payroll eligibility are not checked here.
      </Typography.Paragraph>
      {result?.status === 'failed' ? <Alert type="error" showIcon message={result.message} /> : null}
      {result?.status === 'ok' ? (
        assignment && totals ? (
          <Alert
            type="info"
            showIcon
            message={`On ${formatDate(result.value.date)}: version ${assignment.version} (${stateLabels[assignment.state]}) is valid.`}
            description={`Recurring earnings ${formatMinor(totals.earnings)} · Recurring deductions ${formatMinor(totals.deductions)} · Net recurring salary ${formatMinor(totals.net)} ${assignment.currency}`}
          />
        ) : (
          <Alert type="info" showIcon message={`No salary assignment is valid on ${formatDate(result.value.date)}.`} />
        )
      ) : null}
    </Card>
  );
}

// ---------------------------------------------------------------------------------------------- Assignment and revision draft

type DraftLine = { key: number; headId?: string; amount: string; locked: boolean };

type Draft = {
  expected: ExpectedLatest;
  basedOn: string;
  episodeId?: string;
  from: string | null;
  reason: string;
  lines: DraftLine[];
  stale: boolean;
};

let lineKey = 0;

function SalaryDraft({ profile, history, structure, heads, episodes, reloadHistory }: {
  profile: EmployeeProfile;
  history: SalaryHistory;
  structure: Structure;
  heads: Map<string, SalaryHead>;
  episodes: Map<string, ProfileEpisode>;
  reloadHistory: () => Promise<void>;
}) {
  const { message } = AntApp.useApp();
  const [draft, setDraft] = useState<Draft | null>(null);
  const [errors, setErrors] = useState<string[]>([]);
  const [reviewing, setReviewing] = useState(false);
  const [pending, setPending] = useState(false);
  const [conflict, setConflict] = useState(false);
  const submitting = useRef(false);

  const subcategories = useMemo(() => new Map(structure.subcategories.map((item) => [item.id, item])), [structure.subcategories]);
  /** Heads that may be newly added: active recurring-salary heads under an active subcategory. */
  const eligible = useMemo(
    () => structure.heads.filter((head) => head.active && head.payroll_usage === 'recurring_salary' && (head.subcategory_id === null || subcategories.get(head.subcategory_id)?.active === true)),
    [structure.heads, subcategories],
  );
  const eligibleIds = useMemo(() => new Set(eligible.map((head) => head.id)), [eligible]);

  /** The predecessor a revision builds on: the current version in the same episode. None after a void, on a rehire or for a first salary. */
  function baseFor(episodeId: string | undefined): SalaryAssignment | undefined {
    return history.versions.find((row) => row.state === 'current' && row.employment_episode_id === episodeId);
  }

  function linesFor(episodeId: string | undefined): DraftLine[] {
    const base = baseFor(episodeId);
    if (!base) {
      return [{ key: ++lineKey, amount: '', locked: false }];
    }
    // Revision: start from the predecessor. A line whose head may no longer be newly added can only be carried forward unchanged.
    return base.lines.map((line) => ({ key: ++lineKey, headId: line.pay_component_id, amount: line.monthly_amount, locked: !eligibleIds.has(line.pay_component_id) }));
  }

  function start() {
    const open = profile.episodes.find((episode) => episode.episode_status === 'Open') ?? profile.episodes[0];
    setErrors([]);
    setConflict(false);
    setDraft({
      expected: expectedFrom(history),
      basedOn: history.latest_version === null || history.latest_state === null ? 'no previous salary' : `history version ${history.latest_version} (${stateLabels[history.latest_state]})`,
      episodeId: open?.id,
      from: null,
      reason: '',
      lines: linesFor(open?.id),
      stale: false,
    });
  }

  function update(change: Partial<Draft>) {
    setDraft((previous) => (previous ? { ...previous, ...change } : previous));
  }

  function updateLine(key: number, change: Partial<DraftLine>) {
    setDraft((previous) => (previous ? { ...previous, lines: previous.lines.map((line) => (line.key === key ? { ...line, ...change } : line)) } : previous));
  }

  const lines = useMemo(() => draft?.lines.filter((line) => line.headId).map((line) => ({ pay_component_id: line.headId as string, monthly_amount: line.amount })) ?? [], [draft]);
  const totals = totalsOf(lines.filter((line) => amountPattern.test(line.monthly_amount)), heads);

  function validate(current: Draft): string[] {
    const problems: string[] = [];
    const episode = current.episodeId ? episodes.get(current.episodeId) : undefined;
    if (!episode) {
      problems.push('Choose an employment episode.');
    }
    if (!current.from) {
      problems.push('Choose the effective-from date.');
    } else if (episode) {
      if (current.from < episode.joining_date || (episode.last_working_date !== null && current.from > episode.last_working_date)) {
        problems.push('The effective-from date must be within the employment episode.');
      }
      const base = baseFor(current.episodeId);
      if (base && current.from <= base.effective_from_inclusive) {
        problems.push('A revision must start after the current version starts.');
      }
    }
    if (current.reason.trim() === '') {
      problems.push('Enter a reason.');
    } else if (current.reason.trim().length > 500) {
      problems.push('Use at most 500 characters for the reason.');
    }
    const seen = new Set<string>();
    current.lines.forEach((line, index) => {
      if (!line.headId) {
        problems.push(`Line ${index + 1}: choose a salary head.`);
      } else if (seen.has(line.headId)) {
        problems.push(`Line ${index + 1}: each salary head can appear only once.`);
      } else {
        seen.add(line.headId);
      }
      if (!amountPattern.test(line.amount)) {
        problems.push(`Line ${index + 1}: enter an amount of zero or more with at most 12 digits and 2 decimal places.`);
      }
    });
    if (current.lines.length === 0) {
      problems.push('Add at least one salary line.');
    } else if (!current.lines.some((line) => line.headId && heads.get(line.headId)?.kind === 'earning')) {
      problems.push('Add at least one earning line.');
    }
    return problems;
  }

  function review() {
    if (!draft) {
      return;
    }
    const problems = validate(draft);
    setErrors(problems);
    if (problems.length === 0) {
      setConflict(false);
      setReviewing(true);
    }
  }

  async function submit() {
    if (!draft || submitting.current || draft.stale || !draft.episodeId || !draft.from) {
      return;
    }
    submitting.current = true;
    setPending(true);
    const result = await assignSalary({
      employee_id: profile.id,
      employment_episode_id: draft.episodeId,
      effective_from_inclusive: draft.from,
      reason: draft.reason.trim(),
      ...draft.expected,
      lines,
    });
    submitting.current = false;
    setPending(false);
    if (result.status === 'ok') {
      message.success(`Salary version ${result.body.version} saved.`);
      setReviewing(false);
      setDraft(null);
      await reloadHistory();
    } else if (result.status === 'conflict') {
      setConflict(true);
    } else if (result.status === 'invalid') {
      setReviewing(false);
      setErrors(describeErrors(result.errors));
    } else if (result.status !== 'aborted') {
      setReviewing(false);
      setErrors([result.message]);
    }
  }

  async function reloadAfterConflict() {
    await reloadHistory();
    setReviewing(false);
    setConflict(false);
    update({ stale: true });
  }

  if (!draft) {
    return (
      <Card size="small" title="New salary assignment or revision">
        <Space direction="vertical">
          <Typography.Text type="secondary">
            {history.versions.some((row) => row.state === 'current') ? 'Revise the current salary from a new effective date.' : 'Create the salary for an employment episode.'}
          </Typography.Text>
          <Button type="primary" icon={<PlusOutlined />} onClick={start} disabled={profile.episodes.length === 0}>
            {history.versions.some((row) => row.state === 'current') ? 'Start a revision' : 'Start a salary assignment'}
          </Button>
        </Space>
      </Card>
    );
  }

  const selectedHeads = new Set(draft.lines.map((line) => line.headId).filter(Boolean));

  return (
    <Card size="small" title="New salary assignment or revision" extra={<Button onClick={() => { setDraft(null); setErrors([]); }} disabled={pending}>Discard draft</Button>}>
      <Space direction="vertical" size="middle" className="w-full">
        <Typography.Text type="secondary">Based on {draft.basedOn}. This is recurring salary, not payable salary.</Typography.Text>
        {draft.stale ? (
          <Alert
            type="warning"
            showIcon
            message="The salary history changed while you were working."
            description="Review the refreshed history below, then confirm to base this draft on it. Your entries are kept."
            action={<Button onClick={() => update({ stale: false, expected: expectedFrom(history), basedOn: history.latest_version === null || history.latest_state === null ? 'no previous salary' : `history version ${history.latest_version} (${stateLabels[history.latest_state]})` })}>I reviewed it — use the refreshed history</Button>}
          />
        ) : null}
        <FormAlert errors={errors} />
        <div className="grid gap-4 md:grid-cols-3">
          <label className="flex flex-col gap-1 text-sm">
            <span className="font-medium">Employment episode <span className="text-red-600">*</span></span>
            <Select
              aria-label="Employment episode"
              value={draft.episodeId}
              onChange={(value) => update({ episodeId: value, lines: linesFor(value) })}
              options={profile.episodes.map((episode) => ({ value: episode.id, label: episodeLabel(episode) }))}
            />
          </label>
          <label className="flex flex-col gap-1 text-sm">
            <span className="font-medium">Effective from <span className="text-red-600">*</span></span>
            <DateField value={draft.from} onChange={(value) => update({ from: value })} aria-label="Effective from" />
          </label>
          <label className="flex flex-col gap-1 text-sm">
            <span className="font-medium">Reason <span className="text-red-600">*</span></span>
            <Input.TextArea aria-label="Reason" rows={1} maxLength={500} value={draft.reason} onChange={(event) => update({ reason: event.target.value })} />
          </label>
        </div>
        <Table<DraftLine>
          size="small"
          rowKey="key"
          pagination={false}
          dataSource={draft.lines}
          columns={[
            {
              title: 'Salary head',
              key: 'head',
              render: (_, line) => (line.locked ? (
                <span>{headLabel(line.headId ?? '', heads)} <Tag>Carried forward unchanged</Tag></span>
              ) : (
                <Select
                  className="min-w-72"
                  aria-label="Salary head"
                  showSearch
                  optionFilterProp="label"
                  value={line.headId}
                  onChange={(value) => updateLine(line.key, { headId: value })}
                  options={eligible.filter((head) => head.id === line.headId || !selectedHeads.has(head.id)).map((head) => ({ value: head.id, label: `${head.code} — ${head.name} (${mainCategoryLabels[head.kind]})` }))}
                />
              )),
            },
            {
              title: 'Monthly amount',
              key: 'amount',
              render: (_, line) => (
                <Input
                  aria-label="Monthly amount"
                  className="w-44"
                  inputMode="decimal"
                  value={line.amount}
                  disabled={line.locked}
                  status={line.amount !== '' && !amountPattern.test(line.amount) ? 'error' : undefined}
                  onChange={(event) => updateLine(line.key, { amount: event.target.value.trim() })}
                />
              ),
            },
            { title: 'Category', key: 'kind', render: (_, line) => (line.headId && heads.get(line.headId) ? mainCategoryLabels[heads.get(line.headId)!.kind] : '—') },
            { title: '', key: 'remove', render: (_, line) => <Button aria-label="Remove line" icon={<DeleteOutlined />} onClick={() => update({ lines: draft.lines.filter((item) => item.key !== line.key) })} /> },
          ]}
        />
        <Space wrap>
          <Button icon={<PlusOutlined />} onClick={() => update({ lines: [...draft.lines, { key: ++lineKey, amount: '', locked: false }] })}>Add line</Button>
          <Typography.Text>
            Recurring earnings <strong>{formatMinor(totals.earnings)}</strong> · Recurring deductions <strong>{formatMinor(totals.deductions)}</strong> · Net recurring salary <strong>{formatMinor(totals.net)}</strong>
          </Typography.Text>
        </Space>
        <div>
          <Button type="primary" onClick={review} disabled={draft.stale}>Review</Button>
        </div>
      </Space>
      <Modal
        title="Review salary change"
        open={reviewing}
        onCancel={() => (pending ? undefined : setReviewing(false))}
        maskClosable={!pending}
        closable={!pending}
        okText="Confirm and save"
        onOk={() => void submit()}
        okButtonProps={{ disabled: conflict }}
        confirmLoading={pending}
        width={720}
      >
        <Space direction="vertical" className="w-full">
          {conflict ? (
            <Alert
              type="error"
              showIcon
              message="The salary assignment changed since it was loaded. Reload and try again."
              description="Another change was saved for this employee. Reload the history and review it before saving again. Your draft is kept."
              action={<Button onClick={() => void reloadAfterConflict()}>Reload salary history</Button>}
            />
          ) : null}
          <Descriptions size="small" column={1} bordered>
            <Descriptions.Item label="Employee">{profile.employee_code} — {profile.display_name}</Descriptions.Item>
            <Descriptions.Item label="Employment episode">{episodeLabel(draft.episodeId ? episodes.get(draft.episodeId) : undefined)}</Descriptions.Item>
            <Descriptions.Item label="Effective from">{formatDate(draft.from)}</Descriptions.Item>
            <Descriptions.Item label="Reason">{draft.reason.trim()}</Descriptions.Item>
            <Descriptions.Item label="Based on">{draft.basedOn}</Descriptions.Item>
          </Descriptions>
          <LinesTable lines={lines} heads={heads} />
          <TotalsText totals={totals} />
        </Space>
      </Modal>
    </Card>
  );
}

function LinesTable({ lines, heads }: { lines: AssignmentLine[]; heads: Map<string, SalaryHead> }) {
  return (
    <Table<AssignmentLine>
      size="small"
      rowKey="pay_component_id"
      pagination={false}
      dataSource={lines}
      columns={[
        { title: 'Salary head', key: 'head', render: (_, line) => headLabel(line.pay_component_id, heads) },
        { title: 'Category', key: 'kind', render: (_, line) => (heads.get(line.pay_component_id) ? mainCategoryLabels[heads.get(line.pay_component_id)!.kind] : '—') },
        { title: 'Monthly amount', dataIndex: 'monthly_amount', align: 'right', render: (value: string) => formatMinor(toMinor(value) ?? 0n) },
      ]}
    />
  );
}

function TotalsText({ totals }: { totals: Totals }) {
  return (
    <Typography.Text>
      Recurring earnings <strong>{formatMinor(totals.earnings)}</strong> · Recurring deductions <strong>{formatMinor(totals.deductions)}</strong> · Net recurring salary <strong>{formatMinor(totals.net)}</strong>
    </Typography.Text>
  );
}

// ---------------------------------------------------------------------------------------------- History, void and reactivation

function HistoryTable({ history, heads, episodes, employeeId, reloadHistory }: {
  history: SalaryHistory;
  heads: Map<string, SalaryHead>;
  episodes: Map<string, ProfileEpisode>;
  employeeId: string;
  reloadHistory: () => Promise<void>;
}) {
  const [details, setDetails] = useState<SalaryAssignment | null>(null);
  const [voiding, setVoiding] = useState<SalaryAssignment | null>(null);
  const [restoring, setRestoring] = useState<SalaryAssignment | null>(null);
  const versionById = useMemo(() => new Map(history.versions.map((row) => [row.id, row.version])), [history.versions]);
  const voidable = latestLive(history);
  const source = restorationSource(history);
  const rows = useMemo(() => [...history.versions].reverse(), [history.versions]);

  const columns: TableColumnsType<SalaryAssignment> = [
    { title: 'Version', dataIndex: 'version', render: (value: number) => <span>v{value} {value === history.latest_version ? <Tag color="blue">Latest</Tag> : null}</span> },
    { title: 'State', dataIndex: 'state', render: (value: AssignmentState) => <Tag color={stateColors[value]}>{stateLabels[value]}</Tag> },
    { title: 'Episode', dataIndex: 'employment_episode_id', render: (value: string) => episodeLabel(episodes.get(value)) },
    { title: 'From', dataIndex: 'effective_from_inclusive', render: (value: string) => formatDate(value) },
    { title: 'Until', dataIndex: 'effective_until_inclusive', render: (value: string | null) => (value ? formatDate(value) : '—') },
    { title: 'Previous', dataIndex: 'previous_assignment_id', render: (value: string | null) => (value ? `v${versionById.get(value) ?? '?'}` : '—') },
    { title: 'Net recurring', key: 'net', align: 'right', render: (_, row) => formatMinor(totalsOf(row.lines, heads).net) },
    { title: 'Reason', dataIndex: 'reason', ellipsis: true },
    {
      title: 'Actions',
      key: 'actions',
      render: (_, row) => (
        <Space size="small">
          <Button size="small" onClick={() => setDetails(row)}>Details</Button>
          {voidable?.id === row.id ? <Button size="small" danger onClick={() => setVoiding(row)}>Void</Button> : null}
        </Space>
      ),
    },
  ];

  return (
    <Card
      size="small"
      title="Salary history"
      extra={(
        <Space>
          {source ? <Button onClick={() => setRestoring(source)}>Restore version {source.version}</Button> : null}
          <Button icon={<ReloadOutlined />} onClick={() => void reloadHistory()}>Reload</Button>
        </Space>
      )}
    >
      <Table<SalaryAssignment>
        size="small"
        rowKey="id"
        scroll={{ x: true }}
        columns={columns}
        dataSource={rows}
        pagination={{ pageSize: 10, showSizeChanger: true, pageSizeOptions: ['10', '20', '50'] }}
        locale={{ emptyText: 'No salary history for this employee.' }}
      />
      {details ? <DetailsModal row={details} heads={heads} episodes={episodes} versionById={versionById} onClose={() => setDetails(null)} /> : null}
      {voiding ? <VoidModal row={voiding} history={history} onClose={() => setVoiding(null)} reloadHistory={reloadHistory} /> : null}
      {restoring ? <RestoreModal source={restoring} history={history} heads={heads} employeeId={employeeId} onClose={() => setRestoring(null)} reloadHistory={reloadHistory} /> : null}
    </Card>
  );
}

function DetailsModal({ row, heads, episodes, versionById, onClose }: {
  row: SalaryAssignment;
  heads: Map<string, SalaryHead>;
  episodes: Map<string, ProfileEpisode>;
  versionById: Map<string, number>;
  onClose: () => void;
}) {
  return (
    <Modal title={`Salary version ${row.version}`} open onCancel={onClose} footer={<Button onClick={onClose}>Close</Button>} width={720}>
      <Space direction="vertical" className="w-full">
        <Descriptions size="small" column={1} bordered>
          <Descriptions.Item label="State"><Tag color={stateColors[row.state]}>{stateLabels[row.state]}</Tag></Descriptions.Item>
          <Descriptions.Item label="Employment episode">{episodeLabel(episodes.get(row.employment_episode_id))}</Descriptions.Item>
          <Descriptions.Item label="Effective">{formatDate(row.effective_from_inclusive)} to {row.effective_until_inclusive ? formatDate(row.effective_until_inclusive) : 'open'}</Descriptions.Item>
          <Descriptions.Item label="Previous version">{row.previous_assignment_id ? `v${versionById.get(row.previous_assignment_id) ?? '?'}` : 'None'}</Descriptions.Item>
          <Descriptions.Item label="Reason">{row.reason ?? '—'}</Descriptions.Item>
          <Descriptions.Item label="Currency">{row.currency}</Descriptions.Item>
          {row.voided_at ? <Descriptions.Item label="Voided">{formatDate(row.voided_at.slice(0, 10))} — {row.void_reason ?? ''}</Descriptions.Item> : null}
        </Descriptions>
        <LinesTable lines={row.lines} heads={heads} />
        <TotalsText totals={totalsOf(row.lines, heads)} />
        <Typography.Text type="secondary">Read-only. History is never edited; changes create new versions.</Typography.Text>
      </Space>
    </Modal>
  );
}

function ConflictAlert({ onReload }: { onReload: () => void }) {
  return (
    <Alert
      type="error"
      showIcon
      message="The salary assignment changed since it was loaded. Reload and try again."
      description="Reload the history and review it before trying again."
      action={<Button onClick={onReload}>Reload salary history</Button>}
    />
  );
}

function VoidModal({ row, history, onClose, reloadHistory }: { row: SalaryAssignment; history: SalaryHistory; onClose: () => void; reloadHistory: () => Promise<void> }) {
  const { message } = AntApp.useApp();
  const [expected] = useState<ExpectedLatest>(() => expectedFrom(history));
  const [reason, setReason] = useState('');
  const [errors, setErrors] = useState<string[]>([]);
  const [conflict, setConflict] = useState(false);
  const [pending, setPending] = useState(false);
  const submitting = useRef(false);

  async function submit() {
    if (submitting.current) {
      return;
    }
    if (reason.trim() === '') {
      setErrors(['Enter a reason.']);
      return;
    }
    submitting.current = true;
    setPending(true);
    setErrors([]);
    const result = await voidSalary(row.id, { reason: reason.trim(), ...expected });
    submitting.current = false;
    setPending(false);
    if (result.status === 'ok') {
      message.success(`Salary version ${result.body.version} voided.`);
      onClose();
      await reloadHistory();
    } else if (result.status === 'conflict') {
      setConflict(true);
    } else if (result.status === 'invalid') {
      setErrors(describeErrors(result.errors));
    } else if (result.status !== 'aborted') {
      setErrors([result.message]);
    }
  }

  return (
    <Modal title={`Void salary version ${row.version}`} open onCancel={onClose} maskClosable={!pending} closable={!pending} okText="Void" okButtonProps={{ danger: true, disabled: conflict }} onOk={() => void submit()} confirmLoading={pending}>
      <Space direction="vertical" className="w-full">
        <Alert type="warning" showIcon message="Voiding marks this version as entered in error. It does not reopen the previous version, and it cannot be undone. A replacement or an explicit restoration is a separate, new version." />
        {conflict ? <ConflictAlert onReload={() => { onClose(); void reloadHistory(); }} /> : null}
        <FormAlert errors={errors} />
        <label className="flex flex-col gap-1 text-sm">
          <span className="font-medium">Reason <span className="text-red-600">*</span></span>
          <Input.TextArea aria-label="Void reason" rows={3} maxLength={500} showCount value={reason} onChange={(event) => setReason(event.target.value)} disabled={pending} />
        </label>
      </Space>
    </Modal>
  );
}

function RestoreModal({ source, history, heads, employeeId, onClose, reloadHistory }: {
  source: SalaryAssignment;
  history: SalaryHistory;
  heads: Map<string, SalaryHead>;
  employeeId: string;
  onClose: () => void;
  reloadHistory: () => Promise<void>;
}) {
  const { message } = AntApp.useApp();
  const [expected] = useState<ExpectedLatest>(() => expectedFrom(history));
  const earliest = source.effective_until_inclusive ? dayAfter(source.effective_until_inclusive) : null;
  const [from, setFrom] = useState<string | null>(earliest);
  const [reason, setReason] = useState('');
  const [errors, setErrors] = useState<string[]>([]);
  const [conflict, setConflict] = useState(false);
  const [pending, setPending] = useState(false);
  const submitting = useRef(false);

  async function submit() {
    if (submitting.current) {
      return;
    }
    const problems: string[] = [];
    if (!from) {
      problems.push('Choose the effective-from date.');
    } else if (earliest && from < earliest) {
      problems.push(`The restored version must start on or after ${formatDate(earliest)}.`);
    }
    if (reason.trim() === '') {
      problems.push('Enter a reason.');
    }
    setErrors(problems);
    if (problems.length > 0 || !from) {
      return;
    }
    submitting.current = true;
    setPending(true);
    const result = await reactivateSalary({
      employee_id: employeeId,
      restore_from_assignment_id: source.id,
      effective_from_inclusive: from,
      reason: reason.trim(),
      ...expected,
      // Exactly the restored version's lines; they cannot be changed here.
      lines: source.lines,
    });
    submitting.current = false;
    setPending(false);
    if (result.status === 'ok') {
      message.success(`Version ${source.version} restored as version ${result.body.version}.`);
      onClose();
      await reloadHistory();
    } else if (result.status === 'conflict') {
      setConflict(true);
    } else if (result.status === 'invalid') {
      setErrors(describeErrors(result.errors));
    } else if (result.status !== 'aborted') {
      setErrors([result.message]);
    }
  }

  return (
    <Modal title={`Restore salary version ${source.version}`} open onCancel={onClose} maskClosable={!pending} closable={!pending} okText="Confirm restoration" okButtonProps={{ disabled: conflict }} onOk={() => void submit()} confirmLoading={pending} width={720}>
      <Space direction="vertical" className="w-full">
        <Alert type="info" showIcon message={`The voided latest version is replaced by a new version with exactly the salary of version ${source.version}. Version ${source.version} itself stays closed and unchanged.`} />
        {conflict ? <ConflictAlert onReload={() => { onClose(); void reloadHistory(); }} /> : null}
        <FormAlert errors={errors} />
        <LinesTable lines={source.lines} heads={heads} />
        <TotalsText totals={totalsOf(source.lines, heads)} />
        <div className="grid gap-4 md:grid-cols-2">
          <label className="flex flex-col gap-1 text-sm">
            <span className="font-medium">Effective from <span className="text-red-600">*</span></span>
            <DateField value={from} onChange={setFrom} aria-label="Restoration effective from" disabled={pending} />
          </label>
          <label className="flex flex-col gap-1 text-sm">
            <span className="font-medium">Reason <span className="text-red-600">*</span></span>
            <Input.TextArea aria-label="Restoration reason" rows={2} maxLength={500} value={reason} onChange={(event) => setReason(event.target.value)} disabled={pending} />
          </label>
        </div>
      </Space>
    </Modal>
  );
}
