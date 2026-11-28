import { useCallback, useEffect, useRef, useState } from 'react';
import { ReloadOutlined } from '@ant-design/icons';
import { Alert, Button, Card, Checkbox, DatePicker, Descriptions, Input, Modal, Radio, Space, Table, Tag, Tooltip, Typography } from 'antd';
import type { TableColumnsType } from 'antd';
import dayjs, { type Dayjs } from 'dayjs';
import { FormAlert } from '../components/FormAlert';
import { ShiftRosterLayout } from '../components/ShiftRosterLayout';
import {
  basisDescriptions,
  basisLabels,
  createDraft,
  fetchPolicies,
  publishPolicy,
  updateDraft,
  withdrawPolicy,
  type CalculationBasis,
  type DraftSettings,
  type PolicyList,
  type PolicyResult,
  type PolicyState,
  type PolicyVersion,
} from '../lib/payrollPolicyApi';

/**
 * PAY-M2A-UI: company payroll policy workspace (Payroll Management).
 *
 * The backend is authoritative for every rule: which basis values exist, the
 * one-draft limit, publication and withdrawal eligibility, the company-local
 * date and which published version applies to a payroll month. This page
 * never calculates pay, never chooses the applicable version and never
 * substitutes a default policy. Every change sends the version's revision;
 * a 409 keeps the unsaved values and asks for an explicit refresh. Nothing
 * is retried, and a company change unmounts this page (ShiftRosterLayout).
 */
export function RealSessionPayrollPolicyPage() {
  return (
    <ShiftRosterLayout title="Payroll Policy">
      <PayrollPolicyWorkspace />
    </ShiftRosterLayout>
  );
}

type LoadState =
  | { status: 'loading' }
  | { status: 'ready'; list: PolicyList }
  | { status: 'failed'; message: string; signedOut: boolean };

type DraftForm = { basis: CalculationBasis; month: Dayjs | null; round: boolean };

const fieldLabels: Record<string, string> = {
  effective_from: 'Effective month',
  calculation_basis: 'Calculation method',
  round_net_to_whole_taka: 'Whole-taka net rounding',
  reason: 'Reason',
  expected_revision: 'Revision',
  request: 'Request',
};

const stateColors: Record<PolicyState, string> = { draft: 'gold', published: 'green', withdrawn: 'default' };
const stateLabels: Record<PolicyState, string> = { draft: 'Draft', published: 'Published', withdrawn: 'Withdrawn' };

function monthLabel(value: string | null): string {
  return value === null ? 'Not set' : dayjs(value).format('MMMM YYYY');
}

function timestamp(value: string | null): string {
  return value === null ? '—' : dayjs(value).format('DD-MM-YYYY HH:mm');
}

function formFrom(version: PolicyVersion | null): DraftForm {
  return {
    basis: version?.calculation_basis ?? 'calendar_days',
    month: version?.effective_from ? dayjs(version.effective_from) : null,
    round: version?.round_net_to_whole_taka ?? false,
  };
}

function monthValue(month: Dayjs | null): string | null {
  return month === null ? null : month.startOf('month').format('YYYY-MM-DD');
}

/** Turns a non-ok result into lines for FormAlert (validation) or a single safe message. */
function problems(result: Exclude<PolicyResult<unknown>, { status: 'ok' } | { status: 'aborted' }>): string[] {
  if (result.status === 'invalid') {
    return Object.entries(result.errors).flatMap(([field, messages]) => messages.map((message) => `${fieldLabels[field] ?? 'Request'}: ${message}`));
  }
  return [result.message];
}

function PayrollPolicyWorkspace() {
  const [load, setLoad] = useState<LoadState>({ status: 'loading' });
  const [form, setForm] = useState<DraftForm>(formFrom(null));
  const [dirty, setDirty] = useState(false);
  const [busy, setBusy] = useState(false);
  const [errors, setErrors] = useState<string[]>([]);
  const [conflict, setConflict] = useState(false);
  const [notice, setNotice] = useState<string | null>(null);
  const [publishOpen, setPublishOpen] = useState(false);
  const [withdrawing, setWithdrawing] = useState<PolicyVersion | null>(null);
  const sequence = useRef(0);
  const controller = useRef<AbortController | null>(null);
  const dirtyRef = useRef(false);
  dirtyRef.current = dirty;

  const reload = useCallback(async (keepUnsaved: boolean) => {
    controller.current?.abort();
    const abort = new AbortController();
    controller.current = abort;
    const ticket = ++sequence.current;
    const result = await fetchPolicies(abort.signal);
    // Only the newest request for this mounted page may change the screen.
    if (ticket !== sequence.current || result.status === 'aborted') {
      return;
    }
    if (result.status !== 'ok') {
      setLoad({ status: 'failed', message: problems(result)[0] ?? 'The payroll policy could not be loaded.', signedOut: result.status === 'unauthenticated' });
      return;
    }
    setLoad({ status: 'ready', list: result.body });
    if (!(keepUnsaved && dirtyRef.current)) {
      setForm(formFrom(result.body.versions.find((version) => version.state === 'draft') ?? null));
      setDirty(false);
    }
  }, []);

  useEffect(() => {
    void reload(false);
    return () => {
      // Unmount (including a company change): drop in-flight responses.
      sequence.current++;
      controller.current?.abort();
    };
  }, [reload]);

  if (load.status === 'loading') {
    return <Card loading />;
  }
  if (load.status === 'failed') {
    return (
      <Alert
        type="error"
        showIcon
        message={load.message}
        action={load.signedOut ? <Button href="/login">Sign in</Button> : <Button onClick={() => void reload(false)}>Try again</Button>}
      />
    );
  }

  const versions = load.list.versions;
  const draft = versions.find((version) => version.state === 'draft') ?? null;
  const published = versions.filter((version) => version.state === 'published')
    .sort((a, b) => (b.effective_from ?? '').localeCompare(a.effective_from ?? ''));
  const options = load.list.bases.map((option) => option.value);

  const run = async <T,>(work: () => Promise<PolicyResult<T>>, success: string, after?: () => void): Promise<boolean> => {
    if (busy) {
      return false;
    }
    setBusy(true);
    setErrors([]);
    setNotice(null);
    const result = await work();
    setBusy(false);
    if (result.status === 'aborted') {
      return false;
    }
    if (result.status === 'ok') {
      setConflict(false);
      setDirty(false);
      setNotice(success);
      after?.();
      await reload(false);
      return true;
    }
    if (result.status === 'conflict') {
      setConflict(true);
    }
    setErrors(problems(result));
    return false;
  };

  const changes = (): DraftSettings => {
    if (draft === null) {
      return {};
    }
    const next: DraftSettings = {};
    if (form.basis !== draft.calculation_basis) {
      next.calculation_basis = form.basis;
    }
    if (monthValue(form.month) !== draft.effective_from) {
      next.effective_from = monthValue(form.month);
    }
    if (form.round !== draft.round_net_to_whole_taka) {
      next.round_net_to_whole_taka = form.round;
    }
    return next;
  };
  const pending = changes();
  const hasChanges = Object.keys(pending).length > 0;

  const edit = (next: Partial<DraftForm>) => {
    setForm((current) => ({ ...current, ...next }));
    setDirty(true);
  };

  const columns: TableColumnsType<PolicyVersion> = [
    { title: 'Version', dataIndex: 'version_number', width: 90, render: (value: number) => `v${value}` },
    { title: 'State', dataIndex: 'state', width: 110, render: (state: PolicyState) => <Tag color={stateColors[state]}>{stateLabels[state]}</Tag> },
    { title: 'Effective month', dataIndex: 'effective_from', render: (value: string | null) => monthLabel(value) },
    { title: 'Calculation method', dataIndex: 'calculation_basis', render: (value: CalculationBasis) => basisLabels[value] },
    { title: 'Whole-taka rounding', dataIndex: 'round_net_to_whole_taka', width: 150, render: (value: boolean) => (value ? 'Yes' : 'No') },
    {
      title: 'History',
      key: 'history',
      render: (_: unknown, version) => (
        <Space direction="vertical" size={0} className="text-xs">
          <span>Created {timestamp(version.created_at)}</span>
          {version.state === 'draft' ? <span>Last edited {timestamp(version.updated_at)}</span> : null}
          {version.published_at ? <span>Published {timestamp(version.published_at)}</span> : null}
          {version.withdrawn_at ? <span>Withdrawn {timestamp(version.withdrawn_at)}</span> : null}
          {version.withdrawal_reason ? <span>Reason: {version.withdrawal_reason}</span> : null}
          <Tooltip title={`Created by ${version.created_by_user_id}${version.published_by_user_id ? `; published by ${version.published_by_user_id}` : ''}${version.withdrawn_by_user_id ? `; withdrawn by ${version.withdrawn_by_user_id}` : ''}`}>
            <Typography.Text type="secondary" className="text-xs">User IDs</Typography.Text>
          </Tooltip>
        </Space>
      ),
    },
    {
      title: 'Actions',
      key: 'actions',
      width: 130,
      render: (_: unknown, version) => {
        if (version.state === 'published') {
          return <Button size="small" danger disabled={busy} onClick={() => { setErrors([]); setWithdrawing(version); }}>Withdraw</Button>;
        }
        if (version.state === 'draft') {
          return <Typography.Text type="secondary">Edit above</Typography.Text>;
        }
        return <Typography.Text type="secondary">Read-only</Typography.Text>;
      },
    },
  ];

  return (
    <Space direction="vertical" size="large" className="w-full">
      {conflict ? (
        <Alert
          type="warning"
          showIcon
          message="This payroll policy changed since you loaded it."
          description="Your unsaved values are kept on this page. Refresh to load the latest version, review it, and then save or publish again. Nothing was sent automatically."
          action={<Button icon={<ReloadOutlined />} disabled={busy} onClick={() => { setConflict(false); setErrors([]); void reload(true); }}>Refresh and review</Button>}
        />
      ) : null}
      {notice ? <Alert type="success" showIcon closable message={notice} onClose={() => setNotice(null)} /> : null}
      <FormAlert errors={publishOpen || withdrawing ? [] : errors} />

      <Card title="Policy overview" extra={<Button icon={<ReloadOutlined />} disabled={busy} onClick={() => void reload(dirty)}>Refresh</Button>}>
        <Space direction="vertical" className="w-full">
          <Typography.Text type="secondary">
            These settings apply to the active company shown in the header. The server decides which published version applies to each payroll month:
            the latest published version whose effective month is on or before that month. This page does not calculate pay or choose the applicable version.
          </Typography.Text>
          {published.length === 0 ? (
            <Alert type="warning" showIcon message="No published payroll policy" description="Payroll cannot be calculated for this company until a policy is published. No default policy is applied." />
          ) : (
            <Descriptions size="small" column={1} bordered>
              {published.map((version) => (
                <Descriptions.Item key={version.id} label={`From ${monthLabel(version.effective_from)}`}>
                  v{version.version_number} · {basisLabels[version.calculation_basis]} · whole-taka rounding {version.round_net_to_whole_taka ? 'on' : 'off'}
                </Descriptions.Item>
              ))}
            </Descriptions>
          )}
          <Typography.Text>
            {draft === null ? 'There is no draft.' : `Draft v${draft.version_number}: ${basisLabels[draft.calculation_basis]}, effective month ${monthLabel(draft.effective_from)}, whole-taka rounding ${draft.round_net_to_whole_taka ? 'on' : 'off'}.`}
          </Typography.Text>
        </Space>
      </Card>

      <Card title={draft === null ? 'Create a policy draft' : `Draft configuration (v${draft.version_number})`}>
        <Space direction="vertical" size="middle" className="w-full">
          <div>
            <Typography.Text strong>Calculation method</Typography.Text>
            <Radio.Group className="mt-2 flex flex-col gap-2" value={form.basis} disabled={busy} onChange={(event) => edit({ basis: event.target.value as CalculationBasis })}>
              {options.map((value) => (
                <Radio key={value} value={value}>
                  <span className="font-semibold">{basisLabels[value]}</span>
                  {value === 'calendar_days' ? <Tag className="ml-2">Default for new drafts</Tag> : null}
                  <div className="text-xs text-slate-600">{basisDescriptions[value]}</div>
                </Radio>
              ))}
            </Radio.Group>
          </div>
          <div>
            <Typography.Text strong>Effective month</Typography.Text>
            <div className="mt-2">
              <DatePicker picker="month" format="MMMM YYYY" value={form.month} disabled={busy} allowClear placeholder="Choose a month (needed to publish)" onChange={(value) => edit({ month: value })} />
            </div>
            <Typography.Text type="secondary" className="text-xs">A draft can be saved without a month. Publishing needs one, and the server checks it against calculated payroll periods.</Typography.Text>
          </div>
          <Checkbox checked={form.round} disabled={busy} onChange={(event) => edit({ round: event.target.checked })}>
            Round net salary to the whole taka (shown as a separate adjustment line)
          </Checkbox>
          <Space wrap>
            {draft === null ? (
              <Button type="primary" loading={busy} onClick={() => void run(() => createDraft({ calculation_basis: form.basis, effective_from: monthValue(form.month), round_net_to_whole_taka: form.round }), 'The draft was created.')}>
                Create draft
              </Button>
            ) : (
              <>
                <Button type="primary" loading={busy} disabled={!hasChanges || conflict} onClick={() => void run(() => updateDraft(draft.id, draft.revision, pending), 'The draft was saved.')}>
                  Save Draft
                </Button>
                <Tooltip title={hasChanges ? 'Save the draft first.' : draft.effective_from === null ? 'Choose and save an effective month first.' : ''}>
                  <Button disabled={busy || hasChanges || conflict || draft.effective_from === null} onClick={() => { setErrors([]); setPublishOpen(true); }}>
                    Review &amp; Publish
                  </Button>
                </Tooltip>
              </>
            )}
          </Space>
          <Typography.Text type="secondary" className="text-xs">Drafts are never deleted. A published version can't be edited; create a new draft for later changes.</Typography.Text>
        </Space>
      </Card>

      <Card title="Policy history">
        <Table rowKey="id" size="small" columns={columns} dataSource={versions} pagination={{ pageSize: 10, hideOnSinglePage: true }} scroll={{ x: 900 }} locale={{ emptyText: 'No payroll policy versions yet.' }} />
      </Card>

      {draft !== null ? (
        <Modal
          open={publishOpen}
          title={`Publish payroll policy v${draft.version_number}?`}
          okText="Publish"
          okButtonProps={{ loading: busy }}
          cancelButtonProps={{ disabled: busy }}
          closable={!busy}
          maskClosable={!busy}
          onCancel={() => setPublishOpen(false)}
          onOk={() => void run(() => publishPolicy(draft.id, draft.revision), 'The policy was published.', () => setPublishOpen(false))}
        >
          <Space direction="vertical" className="w-full">
            <Descriptions size="small" column={1} bordered>
              <Descriptions.Item label="Effective month">{monthLabel(draft.effective_from)}</Descriptions.Item>
              <Descriptions.Item label="Calculation method">{basisLabels[draft.calculation_basis]}</Descriptions.Item>
              <Descriptions.Item label="Whole-taka rounding">{draft.round_net_to_whole_taka ? 'On' : 'Off'}</Descriptions.Item>
            </Descriptions>
            <Typography.Text>Once published, this configuration can never be changed. The server refuses publication into a month at or before a calculated or finalized payroll period, or a month that already has a published policy.</Typography.Text>
            <FormAlert errors={errors} />
          </Space>
        </Modal>
      ) : null}

      <WithdrawModal
        version={withdrawing}
        busy={busy}
        errors={errors}
        onCancel={() => { setWithdrawing(null); setErrors([]); }}
        onConfirm={(reason) => {
          const target = withdrawing;
          if (target !== null) {
            void run(() => withdrawPolicy(target.id, target.revision, reason), 'The policy was withdrawn.', () => setWithdrawing(null));
          }
        }}
      />
    </Space>
  );
}

function WithdrawModal({ version, busy, errors, onCancel, onConfirm }: {
  version: PolicyVersion | null;
  busy: boolean;
  errors: string[];
  onCancel: () => void;
  onConfirm: (reason: string) => void;
}) {
  const [reason, setReason] = useState('');
  useEffect(() => {
    setReason('');
  }, [version?.id]);
  const trimmed = reason.trim();

  return (
    <Modal
      open={version !== null}
      title={version ? `Withdraw payroll policy v${version.version_number}?` : ''}
      okText="Withdraw"
      okButtonProps={{ danger: true, loading: busy, disabled: trimmed === '' || trimmed.length > 500 }}
      cancelButtonProps={{ disabled: busy }}
      closable={!busy}
      maskClosable={!busy}
      onCancel={onCancel}
      onOk={() => onConfirm(trimmed)}
    >
      {version ? (
        <Space direction="vertical" className="w-full">
          <Typography.Text>
            Only a published policy whose effective month ({monthLabel(version.effective_from)}) has not yet started for this company, and which no calculated or
            finalized payroll may have used, can be withdrawn. The server makes this check. The version and its history are kept.
          </Typography.Text>
          <Input.TextArea value={reason} maxLength={500} showCount rows={3} disabled={busy} placeholder="Reason (required)" onChange={(event) => setReason(event.target.value)} />
          <FormAlert errors={errors} />
        </Space>
      ) : null}
    </Modal>
  );
}
