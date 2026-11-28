import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { PlusOutlined, ReloadOutlined } from '@ant-design/icons';
import { Alert, App as AntApp, Button, Card, Descriptions, Form, Input, InputNumber, Modal, Select, Space, Statistic, Table, Tabs, Tag, Typography } from 'antd';
import type { FormInstance, TableColumnsType as ColumnsType, TablePaginationConfig } from 'antd';
import { FormAlert } from '../components/FormAlert';
import { ShiftRosterLayout } from '../components/ShiftRosterLayout';
import {
  allowedCalculations,
  calculationLabels,
  codePattern,
  correctSalaryHead,
  correctSubcategory,
  createSalaryHead,
  createSubcategory,
  deactivateSalaryHead,
  deactivateSubcategory,
  fetchSalaryHeads,
  fetchSubcategories,
  mainCategoryLabels,
  payrollUsageLabels,
  purposeLabel,
  type Calculation,
  type MainCategory,
  type PayrollUsage,
  type PurposeDefinition,
  type SalaryHead,
  type SalaryHeadList,
  type SalaryResult,
  type Subcategory,
} from '../lib/salaryStructureApi';

/**
 * PAY-M1c-1: Salary Setup (Payroll Management). Salary heads and company
 * subcategories under the fixed main categories Earnings and Deductions, read
 * and changed only through the existing salary-structure API. Kind and payroll
 * usage come from the server's purpose list and are never sent by the client.
 * Lists are unpaged on the server, so search, filters and paging run here.
 */
export function RealSessionSalaryStructurePage() {
  return (
    <ShiftRosterLayout title="Salary Setup">
      <SalarySetupWorkspace />
    </ShiftRosterLayout>
  );
}

type LoadState =
  | { status: 'loading' }
  | { status: 'ready'; subcategories: Subcategory[]; heads: SalaryHeadList }
  | { status: 'failed'; message: string; signedOut: boolean };

type ActiveFilter = 'all' | 'active' | 'inactive';

const pageSizes = ['10', '20', '50', '100'];

function failure(result: SalaryResult<unknown>): { message: string; signedOut: boolean } {
  if (result.status === 'ok' || result.status === 'aborted' || result.status === 'invalid') {
    return { message: 'The salary setup could not be loaded. Try again.', signedOut: false };
  }
  return { message: result.message, signedOut: result.status === 'unauthenticated' };
}

function SalarySetupWorkspace() {
  const [state, setState] = useState<LoadState>({ status: 'loading' });
  const [tab, setTab] = useState('heads');
  const controller = useRef<AbortController | null>(null);

  const load = useCallback(async () => {
    controller.current?.abort();
    const abort = new AbortController();
    controller.current = abort;
    // PAY-M1c-3A-UI: a reload after a change keeps the loaded lists on screen, so tabs, search and filters are kept.
    setState((previous) => (previous.status === 'ready' ? previous : { status: 'loading' }));
    const [subcategories, heads] = await Promise.all([fetchSubcategories(abort.signal), fetchSalaryHeads(abort.signal)]);
    if (abort.signal.aborted || subcategories.status === 'aborted' || heads.status === 'aborted') {
      return;
    }
    if (subcategories.status !== 'ok') {
      setState({ status: 'failed', ...failure(subcategories) });
      return;
    }
    if (heads.status !== 'ok') {
      setState({ status: 'failed', ...failure(heads) });
      return;
    }
    setState({ status: 'ready', subcategories: subcategories.body, heads: heads.body });
  }, []);

  useEffect(() => {
    void load();
    return () => controller.current?.abort();
  }, [load]);

  if (state.status === 'loading') {
    return <Card loading aria-busy="true" />;
  }
  if (state.status === 'failed') {
    return (
      <Alert
        type="error"
        showIcon
        message={state.message}
        action={state.signedOut ? <Button href="/login">Sign in</Button> : <Button onClick={() => void load()}>Try again</Button>}
      />
    );
  }

  const { subcategories, heads } = state;
  const recurring = heads.heads.filter((head) => head.active && head.payroll_usage === 'recurring_salary');

  return (
    <Space direction="vertical" size="large" className="w-full">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <Typography.Paragraph className="mb-0 max-w-3xl text-stone-600">
          Payroll Management · Configure the salary heads used in employee salary assignments. Main categories are fixed
          (Earnings and Deductions); subcategories group heads within them. Deactivation keeps every existing salary record unchanged.
        </Typography.Paragraph>
        <Button icon={<ReloadOutlined />} onClick={() => void load()}>Refresh</Button>
      </div>
      <div className="grid grid-cols-2 gap-4 lg:grid-cols-4">
        <Card size="small"><Statistic title="Active salary heads" value={heads.heads.filter((head) => head.active).length} suffix={`/ ${heads.heads.length}`} /></Card>
        <Card size="small"><Statistic title="Active recurring earnings" value={recurring.filter((head) => head.kind === 'earning').length} /></Card>
        <Card size="small"><Statistic title="Active recurring deductions" value={recurring.filter((head) => head.kind === 'deduction').length} /></Card>
        <Card size="small"><Statistic title="Active subcategories" value={subcategories.filter((item) => item.active).length} suffix={`/ ${subcategories.length}`} /></Card>
      </div>
      <Tabs
        activeKey={tab}
        onChange={setTab}
        items={[
          { key: 'heads', label: 'Salary Heads', children: <SalaryHeadsTab subcategories={subcategories} list={heads} onChanged={load} /> },
          { key: 'subcategories', label: 'Subcategories', children: <SubcategoriesTab subcategories={subcategories} heads={heads.heads} onChanged={load} /> },
        ]}
      />
    </Space>
  );
}

function ActiveTag({ active }: { active: boolean }) {
  return active ? <Tag color="green">Active</Tag> : <Tag>Inactive</Tag>;
}

function KindTag({ kind }: { kind: MainCategory }) {
  return <Tag color={kind === 'earning' ? 'blue' : 'orange'}>{mainCategoryLabels[kind]}</Tag>;
}

function UsageTag({ usage }: { usage: PayrollUsage }) {
  const color = usage === 'recurring_salary' ? 'geekblue' : usage === 'approved_flat_input' ? 'purple' : 'default';
  return <Tag color={color}>{payrollUsageLabels[usage]}</Tag>;
}

function matchesStatus(active: boolean, filter: ActiveFilter): boolean {
  return filter === 'all' || (filter === 'active') === active;
}

function matchesSearch(code: string, name: string, search: string): boolean {
  const needle = search.trim().toLowerCase();
  return needle === '' || code.toLowerCase().includes(needle) || name.toLowerCase().includes(needle);
}

/** Paging that returns to the first page whenever a filter changes. */
function usePaging(...deps: unknown[]) {
  const [paging, setPaging] = useState({ current: 1, pageSize: 20 });
  useEffect(() => {
    setPaging((previous) => ({ ...previous, current: 1 }));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, deps);
  const pagination: TablePaginationConfig = {
    ...paging,
    showSizeChanger: true,
    pageSizeOptions: pageSizes,
    showTotal: (total) => `${total} records`,
    onChange: (current, pageSize) => setPaging({ current: pageSize === paging.pageSize ? current : 1, pageSize }),
  };
  return pagination;
}

/** Splits a salary 422 into field errors (shown on the form) and other errors (shown in the alert). */
function applyErrors<T>(form: FormInstance<T>, fields: string[], errors: Record<string, string[]>): string[] {
  const other: string[] = [];
  const known: { name: string; errors: string[] }[] = [];
  for (const [field, messages] of Object.entries(errors)) {
    if (fields.includes(field)) {
      known.push({ name: field, errors: messages });
    } else {
      other.push(...messages);
    }
  }
  form.setFields(known as Parameters<FormInstance<T>['setFields']>[0]);
  return other;
}

function resultMessage(result: SalaryResult<unknown>): string {
  return result.status === 'ok' || result.status === 'aborted' || result.status === 'invalid' ? '' : result.message;
}

// ---------------------------------------------------------------------------------------------- Salary heads

function SalaryHeadsTab({ subcategories, list, onChanged }: { subcategories: Subcategory[]; list: SalaryHeadList; onChanged: () => Promise<void> }) {
  const [search, setSearch] = useState('');
  const [kind, setKind] = useState<MainCategory | 'all'>('all');
  const [subcategory, setSubcategory] = useState<string>('all');
  const [purpose, setPurpose] = useState<string>('all');
  const [usage, setUsage] = useState<PayrollUsage | 'all'>('all');
  const [status, setStatus] = useState<ActiveFilter>('all');
  const [creating, setCreating] = useState(false);
  const [editing, setEditing] = useState<SalaryHead | null>(null);
  const [deactivating, setDeactivating] = useState<SalaryHead | null>(null);
  const pagination = usePaging(search, kind, subcategory, purpose, usage, status);

  const subcategoryById = useMemo(() => new Map(subcategories.map((item) => [item.id, item])), [subcategories]);
  const rows = useMemo(
    () => list.heads.filter((head) => matchesSearch(head.code, head.name, search) && (kind === 'all' || head.kind === kind)
      && (subcategory === 'all' || head.subcategory_id === subcategory) && (purpose === 'all' || head.purpose === purpose)
      && (usage === 'all' || head.payroll_usage === usage) && matchesStatus(head.active, status)),
    [list.heads, search, kind, subcategory, purpose, usage, status],
  );

  const columns: ColumnsType<SalaryHead> = [
    { title: 'Code', dataIndex: 'code', render: (code: string) => <Typography.Text code>{code}</Typography.Text> },
    { title: 'Name', dataIndex: 'name' },
    { title: 'Main category', dataIndex: 'kind', render: (value: MainCategory) => <KindTag kind={value} /> },
    {
      title: 'Subcategory',
      key: 'subcategory',
      render: (_, head) => {
        const parent = head.subcategory_id ? subcategoryById.get(head.subcategory_id) : undefined;
        return parent ? <span>{parent.name} {parent.active ? null : <Tag>Inactive</Tag>}</span> : <span className="text-stone-500">{head.subcategory_code ?? '—'}</span>;
      },
    },
    { title: 'Purpose', dataIndex: 'purpose', render: (value: string) => purposeLabel(value) },
    { title: 'Payroll usage', dataIndex: 'payroll_usage', render: (value: PayrollUsage) => <UsageTag usage={value} /> },
    { title: 'Calculation', dataIndex: 'calculation', render: (value: Calculation) => calculationLabels[value] },
    { title: 'Order', dataIndex: 'display_order', align: 'right' },
    { title: 'Status', dataIndex: 'active', render: (value: boolean) => <ActiveTag active={value} /> },
    {
      title: 'Actions',
      key: 'actions',
      render: (_, head) => (
        <Space size="small">
          <Button size="small" onClick={() => setEditing(head)}>Edit</Button>
          {head.active ? <Button size="small" danger onClick={() => setDeactivating(head)}>Deactivate</Button> : null}
        </Space>
      ),
    },
  ];

  return (
    <Space direction="vertical" size="middle" className="w-full">
      <div className="flex flex-wrap gap-2">
        <Input.Search allowClear className="w-64" placeholder="Search name or code" aria-label="Search salary heads" value={search} onChange={(event) => setSearch(event.target.value)} />
        <Select className="w-40" aria-label="Main category" value={kind} onChange={setKind} options={[{ value: 'all', label: 'All categories' }, { value: 'earning', label: 'Earnings' }, { value: 'deduction', label: 'Deductions' }]} />
        <Select className="w-52" aria-label="Subcategory" value={subcategory} onChange={setSubcategory} showSearch optionFilterProp="label"
          options={[{ value: 'all', label: 'All subcategories' }, ...subcategories.map((item) => ({ value: item.id, label: `${item.name} (${mainCategoryLabels[item.kind]})` }))]} />
        <Select className="w-48" aria-label="Purpose" value={purpose} onChange={setPurpose}
          options={[{ value: 'all', label: 'All purposes' }, ...list.purposes.map((item) => ({ value: item.purpose, label: purposeLabel(item.purpose) }))]} />
        <Select className="w-48" aria-label="Payroll usage" value={usage} onChange={setUsage}
          options={[{ value: 'all', label: 'All usages' }, ...Object.entries(payrollUsageLabels).map(([value, label]) => ({ value, label }))]} />
        <Select className="w-36" aria-label="Status" value={status} onChange={setStatus} options={[{ value: 'all', label: 'All statuses' }, { value: 'active', label: 'Active' }, { value: 'inactive', label: 'Inactive' }]} />
        <Button type="primary" icon={<PlusOutlined />} className="ml-auto" onClick={() => setCreating(true)} disabled={!subcategories.some((item) => item.active)}>
          New salary head
        </Button>
      </div>
      <Typography.Text type="secondary">
        Only recurring-salary heads can be used in employee salary assignments. Approved flat input and classification-only heads are not part of recurring salary.
      </Typography.Text>
      <Table<SalaryHead>
        rowKey="id"
        size="middle"
        scroll={{ x: true }}
        columns={columns}
        dataSource={rows}
        pagination={pagination}
        locale={{ emptyText: list.heads.length === 0 ? 'No salary heads yet. Create the first one.' : 'No salary heads match the filters.' }}
      />
      {creating ? <CreateHeadModal subcategories={subcategories} purposes={list.purposes} onClose={() => setCreating(false)} onSaved={onChanged} /> : null}
      {editing ? <EditHeadModal head={editing} onClose={() => setEditing(null)} onSaved={onChanged} /> : null}
      {deactivating ? (
        <DeactivateModal
          title={`Deactivate salary head ${deactivating.code}`}
          explanation="The head cannot be used for new salary lines after this. Existing salary assignments and history keep it unchanged. Deactivation cannot be undone."
          submit={(reason) => deactivateSalaryHead(deactivating.id, reason)}
          onClose={() => setDeactivating(null)}
          onSaved={onChanged}
        />
      ) : null}
    </Space>
  );
}

type HeadForm = { subcategory_id?: string; purpose?: string; calculation: Calculation; code: string; name: string; display_order: number };

function CreateHeadModal({ subcategories, purposes, onClose, onSaved }: { subcategories: Subcategory[]; purposes: PurposeDefinition[]; onClose: () => void; onSaved: () => Promise<void> }) {
  const { message } = AntApp.useApp();
  const [form] = Form.useForm<HeadForm>();
  const [pending, setPending] = useState(false);
  const [alerts, setAlerts] = useState<string[]>([]);
  const subcategoryId = Form.useWatch('subcategory_id', form);
  const purposeValue = Form.useWatch('purpose', form);

  const active = subcategories.filter((item) => item.active);
  const selected = active.find((item) => item.id === subcategoryId);
  // Only purposes whose main category matches the subcategory (the backend refuses any other pairing).
  const compatible = purposes.filter((item) => !selected || item.kind === selected.kind);
  const definition = purposes.find((item) => item.purpose === purposeValue);
  const calculations = allowedCalculations(definition);

  useEffect(() => {
    if (purposeValue && !compatible.some((item) => item.purpose === purposeValue)) {
      form.setFieldValue('purpose', undefined);
    }
  }, [compatible, purposeValue, form]);

  useEffect(() => {
    if (!calculations.includes(form.getFieldValue('calculation'))) {
      form.setFieldValue('calculation', 'fixed_monthly');
    }
  }, [calculations, form]);

  async function save(values: HeadForm) {
    if (pending || !values.subcategory_id || !values.purpose) {
      return;
    }
    setPending(true);
    setAlerts([]);
    const result = await createSalaryHead({
      subcategory_id: values.subcategory_id, code: values.code, name: values.name.trim(), purpose: values.purpose,
      calculation: values.calculation, display_order: values.display_order,
    });
    setPending(false);
    if (result.status === 'ok') {
      message.success(`Salary head ${result.body.code} created.`);
      onClose();
      await onSaved();
    } else if (result.status === 'invalid') {
      setAlerts(applyErrors(form, ['subcategory_id', 'purpose', 'calculation', 'code', 'name', 'display_order'], result.errors));
    } else if (result.status !== 'aborted') {
      setAlerts([resultMessage(result)]);
    }
  }

  return (
    <Modal title="New salary head" open onCancel={onClose} maskClosable={!pending} closable={!pending} okText="Create" onOk={() => form.submit()} confirmLoading={pending} destroyOnHidden>
      <Space direction="vertical" className="w-full">
        <FormAlert errors={alerts} />
        <Form<HeadForm> form={form} layout="vertical" requiredMark initialValues={{ calculation: 'fixed_monthly', display_order: 0 }} onFinish={(values) => void save(values)} disabled={pending}>
          <Form.Item name="subcategory_id" label="Subcategory" rules={[{ required: true, message: 'Choose an active subcategory.' }]} extra="Only active subcategories can receive new heads.">
            <Select showSearch optionFilterProp="label" options={active.map((item) => ({ value: item.id, label: `${item.name} (${mainCategoryLabels[item.kind]})` }))} />
          </Form.Item>
          <Form.Item name="purpose" label="Purpose" rules={[{ required: true, message: 'Choose a purpose.' }]}>
            <Select options={compatible.map((item) => ({ value: item.purpose, label: `${purposeLabel(item.purpose)} — ${payrollUsageLabels[item.payroll_usage]}` }))} />
          </Form.Item>
          {definition ? (
            <Typography.Paragraph type="secondary" className="-mt-2">
              Main category: {mainCategoryLabels[definition.kind]} · Payroll usage: {payrollUsageLabels[definition.payroll_usage]} (set by the system for this purpose)
            </Typography.Paragraph>
          ) : null}
          <Form.Item name="calculation" label="Calculation method" rules={[{ required: true }]} extra={calculations.length === 1 ? 'This purpose uses the fixed monthly calculation.' : undefined}>
            <Select options={calculations.map((value) => ({ value, label: calculationLabels[value] }))} />
          </Form.Item>
          <Form.Item name="code" label="Code" normalize={(value: string) => value.toUpperCase()}
            rules={[{ required: true, message: 'Enter a code.' }, { pattern: codePattern, message: 'Start with a capital letter; use capital letters, digits and underscores (2-30 characters).' }]}>
            <Input maxLength={30} autoComplete="off" />
          </Form.Item>
          <Form.Item name="name" label="Name" rules={[{ required: true, whitespace: true, message: 'Enter a name.' }, { max: 120, message: 'Use at most 120 characters.' }]}>
            <Input maxLength={120} autoComplete="off" />
          </Form.Item>
          <Form.Item name="display_order" label="Display order" rules={[{ required: true, message: 'Enter a display order.' }]}>
            <InputNumber min={0} precision={0} className="w-40" />
          </Form.Item>
        </Form>
      </Space>
    </Modal>
  );
}

function EditHeadModal({ head, onClose, onSaved }: { head: SalaryHead; onClose: () => void; onSaved: () => Promise<void> }) {
  const { message } = AntApp.useApp();
  const [form] = Form.useForm<{ name: string; display_order: number }>();
  const [pending, setPending] = useState(false);
  const [alerts, setAlerts] = useState<string[]>([]);

  async function save(values: { name: string; display_order: number }) {
    if (pending) {
      return;
    }
    setPending(true);
    setAlerts([]);
    const result = await correctSalaryHead(head.id, { name: values.name.trim(), display_order: values.display_order });
    setPending(false);
    if (result.status === 'ok') {
      message.success(`Salary head ${result.body.code} updated.`);
      onClose();
      await onSaved();
    } else if (result.status === 'invalid') {
      setAlerts(applyErrors(form, ['name', 'display_order'], result.errors));
    } else if (result.status !== 'aborted') {
      setAlerts([resultMessage(result)]);
    }
  }

  return (
    <Modal title={`Edit salary head ${head.code}`} open onCancel={onClose} maskClosable={!pending} closable={!pending} okText="Save" onOk={() => form.submit()} confirmLoading={pending} destroyOnHidden>
      <Space direction="vertical" className="w-full">
        <Typography.Paragraph type="secondary">
          Only the name and display order can be corrected. Code, category, subcategory, purpose, usage and calculation cannot change.
          {head.active ? null : ' This head is inactive; corrections are still recorded in the audit trail.'}
        </Typography.Paragraph>
        <FormAlert errors={alerts} />
        <Form form={form} layout="vertical" requiredMark initialValues={{ name: head.name, display_order: head.display_order }} onFinish={(values) => void save(values)} disabled={pending}>
          <Form.Item name="name" label="Name" rules={[{ required: true, whitespace: true, message: 'Enter a name.' }, { max: 120, message: 'Use at most 120 characters.' }]}>
            <Input maxLength={120} autoComplete="off" />
          </Form.Item>
          <Form.Item name="display_order" label="Display order" rules={[{ required: true, message: 'Enter a display order.' }]}>
            <InputNumber min={0} precision={0} className="w-40" />
          </Form.Item>
        </Form>
      </Space>
    </Modal>
  );
}

// ---------------------------------------------------------------------------------------------- Subcategories

function SubcategoriesTab({ subcategories, heads, onChanged }: { subcategories: Subcategory[]; heads: SalaryHead[]; onChanged: () => Promise<void> }) {
  const [search, setSearch] = useState('');
  const [kind, setKind] = useState<MainCategory | 'all'>('all');
  const [status, setStatus] = useState<ActiveFilter>('all');
  const [creating, setCreating] = useState(false);
  const [deactivating, setDeactivating] = useState<Subcategory | null>(null);
  const [editing, setEditing] = useState<Subcategory | null>(null);
  const pagination = usePaging(search, kind, status);

  const headCounts = useMemo(() => {
    const counts = new Map<string, number>();
    heads.forEach((head) => {
      if (head.subcategory_id) {
        counts.set(head.subcategory_id, (counts.get(head.subcategory_id) ?? 0) + 1);
      }
    });
    return counts;
  }, [heads]);
  const rows = useMemo(
    () => subcategories.filter((item) => matchesSearch(item.code, item.name, search) && (kind === 'all' || item.kind === kind) && matchesStatus(item.active, status)),
    [subcategories, search, kind, status],
  );

  const columns: ColumnsType<Subcategory> = [
    { title: 'Code', dataIndex: 'code', render: (code: string) => <Typography.Text code>{code}</Typography.Text> },
    { title: 'Name', dataIndex: 'name' },
    { title: 'Main category', dataIndex: 'kind', render: (value: MainCategory) => <KindTag kind={value} /> },
    { title: 'Salary heads', key: 'heads', align: 'right', render: (_, item) => headCounts.get(item.id) ?? 0 },
    { title: 'Order', dataIndex: 'display_order', align: 'right' },
    { title: 'Status', dataIndex: 'active', render: (value: boolean) => <ActiveTag active={value} /> },
    {
      title: 'Actions',
      key: 'actions',
      render: (_, item) => (
        <Space size="small">
          <Button size="small" onClick={() => setEditing(item)}>Edit</Button>
          {item.active ? <Button size="small" danger onClick={() => setDeactivating(item)}>Deactivate</Button> : null}
        </Space>
      ),
    },
  ];

  return (
    <Space direction="vertical" size="middle" className="w-full">
      <div className="flex flex-wrap gap-2">
        <Input.Search allowClear className="w-64" placeholder="Search name or code" aria-label="Search subcategories" value={search} onChange={(event) => setSearch(event.target.value)} />
        <Select className="w-40" aria-label="Main category" value={kind} onChange={setKind} options={[{ value: 'all', label: 'All categories' }, { value: 'earning', label: 'Earnings' }, { value: 'deduction', label: 'Deductions' }]} />
        <Select className="w-36" aria-label="Status" value={status} onChange={setStatus} options={[{ value: 'all', label: 'All statuses' }, { value: 'active', label: 'Active' }, { value: 'inactive', label: 'Inactive' }]} />
        <Button type="primary" icon={<PlusOutlined />} className="ml-auto" onClick={() => setCreating(true)}>New subcategory</Button>
      </div>
      <Typography.Text type="secondary">
        Earnings and Deductions are fixed main categories. A subcategory&apos;s name and display order can be corrected; its code and main category cannot change.
      </Typography.Text>
      <Table<Subcategory>
        rowKey="id"
        size="middle"
        scroll={{ x: true }}
        columns={columns}
        dataSource={rows}
        pagination={pagination}
        locale={{ emptyText: subcategories.length === 0 ? 'No subcategories yet. Create one under Earnings or Deductions.' : 'No subcategories match the filters.' }}
      />
      {creating ? <CreateSubcategoryModal onClose={() => setCreating(false)} onSaved={onChanged} /> : null}
      {editing ? <EditSubcategoryModal subcategory={editing} onClose={() => setEditing(null)} onSaved={onChanged} /> : null}
      {deactivating ? (
        <DeactivateModal
          title={`Deactivate subcategory ${deactivating.code}`}
          explanation="No new salary heads can be created under it, and its heads cannot be newly added to salary assignments. Existing heads, salary assignments and history keep it unchanged. Deactivation cannot be undone."
          submit={(reason) => deactivateSubcategory(deactivating.id, reason)}
          onClose={() => setDeactivating(null)}
          onSaved={onChanged}
        />
      ) : null}
    </Space>
  );
}

/** PAY-M1c-3A-UI: audited name and display-order correction, for active and inactive subcategories. */
function EditSubcategoryModal({ subcategory, onClose, onSaved }: { subcategory: Subcategory; onClose: () => void; onSaved: () => Promise<void> }) {
  const { message } = AntApp.useApp();
  const [form] = Form.useForm<{ name: string; display_order: number }>();
  const [pending, setPending] = useState(false);
  const [alerts, setAlerts] = useState<string[]>([]);
  const name = Form.useWatch('name', form);
  const order = Form.useWatch('display_order', form);
  // Only fields that actually differ are sent; with no difference there is nothing to save.
  const nameChanged = typeof name === 'string' && name.trim() !== subcategory.name;
  const orderChanged = typeof order === 'number' && order !== subcategory.display_order;

  async function save(values: { name: string; display_order: number }) {
    if (pending || (!nameChanged && !orderChanged)) {
      return;
    }
    setPending(true);
    setAlerts([]);
    const result = await correctSubcategory(subcategory.id, {
      ...(nameChanged ? { name: values.name.trim() } : {}),
      ...(orderChanged ? { display_order: values.display_order } : {}),
    });
    setPending(false);
    if (result.status === 'ok') {
      message.success(`Subcategory ${result.body.code} updated.`);
      onClose();
      await onSaved();
    } else if (result.status === 'invalid') {
      setAlerts(applyErrors(form, ['name', 'display_order'], result.errors));
    } else if (result.status !== 'aborted') {
      setAlerts([resultMessage(result)]);
    }
  }

  return (
    <Modal
      title={`Edit subcategory ${subcategory.code}`}
      open
      onCancel={onClose}
      maskClosable={!pending}
      closable={!pending}
      okText="Save"
      okButtonProps={{ disabled: !nameChanged && !orderChanged }}
      onOk={() => form.submit()}
      confirmLoading={pending}
      destroyOnHidden
    >
      <Space direction="vertical" className="w-full">
        <Descriptions size="small" column={1} bordered>
          <Descriptions.Item label="Code"><Typography.Text code>{subcategory.code}</Typography.Text></Descriptions.Item>
          <Descriptions.Item label="Main category"><KindTag kind={subcategory.kind} /></Descriptions.Item>
          <Descriptions.Item label="Status"><ActiveTag active={subcategory.active} /></Descriptions.Item>
        </Descriptions>
        <Typography.Paragraph type="secondary" className="mb-0">
          The change is recorded in the audit trail. Salary heads under this subcategory keep their link and are not changed.
          {subcategory.active ? null : ' This subcategory is inactive; editing does not reactivate it.'}
        </Typography.Paragraph>
        <FormAlert errors={alerts} />
        <Form form={form} layout="vertical" requiredMark initialValues={{ name: subcategory.name, display_order: subcategory.display_order }} onFinish={(values) => void save(values)} disabled={pending}>
          <Form.Item name="name" label="Name" rules={[{ required: true, whitespace: true, message: 'Enter a name.' }, { max: 120, message: 'Use at most 120 characters.' }]}>
            <Input maxLength={120} autoComplete="off" />
          </Form.Item>
          <Form.Item name="display_order" label="Display order" rules={[{ required: true, message: 'Enter a display order.' }]}>
            <InputNumber min={0} precision={0} className="w-40" />
          </Form.Item>
        </Form>
      </Space>
    </Modal>
  );
}

type SubcategoryForm = { kind?: MainCategory; code: string; name: string; display_order: number };

function CreateSubcategoryModal({ onClose, onSaved }: { onClose: () => void; onSaved: () => Promise<void> }) {
  const { message } = AntApp.useApp();
  const [form] = Form.useForm<SubcategoryForm>();
  const [pending, setPending] = useState(false);
  const [alerts, setAlerts] = useState<string[]>([]);

  async function save(values: SubcategoryForm) {
    if (pending || !values.kind) {
      return;
    }
    setPending(true);
    setAlerts([]);
    const result = await createSubcategory({ kind: values.kind, code: values.code, name: values.name.trim(), display_order: values.display_order });
    setPending(false);
    if (result.status === 'ok') {
      message.success(`Subcategory ${result.body.code} created.`);
      onClose();
      await onSaved();
    } else if (result.status === 'invalid') {
      setAlerts(applyErrors(form, ['kind', 'code', 'name', 'display_order'], result.errors));
    } else if (result.status !== 'aborted') {
      setAlerts([resultMessage(result)]);
    }
  }

  return (
    <Modal title="New subcategory" open onCancel={onClose} maskClosable={!pending} closable={!pending} okText="Create" onOk={() => form.submit()} confirmLoading={pending} destroyOnHidden>
      <Space direction="vertical" className="w-full">
        <FormAlert errors={alerts} />
        <Form<SubcategoryForm> form={form} layout="vertical" requiredMark initialValues={{ display_order: 0 }} onFinish={(values) => void save(values)} disabled={pending}>
          <Form.Item name="kind" label="Main category" rules={[{ required: true, message: 'Choose Earnings or Deductions.' }]}>
            <Select options={[{ value: 'earning', label: 'Earnings' }, { value: 'deduction', label: 'Deductions' }]} />
          </Form.Item>
          <Form.Item name="code" label="Code" normalize={(value: string) => value.toUpperCase()}
            rules={[{ required: true, message: 'Enter a code.' }, { pattern: codePattern, message: 'Start with a capital letter; use capital letters, digits and underscores (2-30 characters).' }]}>
            <Input maxLength={30} autoComplete="off" />
          </Form.Item>
          <Form.Item name="name" label="Name" rules={[{ required: true, whitespace: true, message: 'Enter a name.' }, { max: 120, message: 'Use at most 120 characters.' }]}>
            <Input maxLength={120} autoComplete="off" />
          </Form.Item>
          <Form.Item name="display_order" label="Display order" rules={[{ required: true, message: 'Enter a display order.' }]}>
            <InputNumber min={0} precision={0} className="w-40" />
          </Form.Item>
        </Form>
      </Space>
    </Modal>
  );
}

// ---------------------------------------------------------------------------------------------- Shared deactivation

function DeactivateModal({ title, explanation, submit, onClose, onSaved }: {
  title: string;
  explanation: string;
  submit: (reason: string) => Promise<SalaryResult<unknown>>;
  onClose: () => void;
  onSaved: () => Promise<void>;
}) {
  const { message } = AntApp.useApp();
  const [form] = Form.useForm<{ reason: string }>();
  const [pending, setPending] = useState(false);
  const [alerts, setAlerts] = useState<string[]>([]);

  async function save(values: { reason: string }) {
    if (pending) {
      return;
    }
    setPending(true);
    setAlerts([]);
    const result = await submit(values.reason.trim());
    setPending(false);
    if (result.status === 'ok') {
      message.success('Deactivated.');
      onClose();
      await onSaved();
    } else if (result.status === 'invalid') {
      setAlerts(applyErrors(form, ['reason'], result.errors));
    } else if (result.status !== 'aborted') {
      setAlerts([resultMessage(result)]);
    }
  }

  return (
    <Modal title={title} open onCancel={onClose} maskClosable={!pending} closable={!pending} okText="Deactivate" okButtonProps={{ danger: true }} onOk={() => form.submit()} confirmLoading={pending} destroyOnHidden>
      <Space direction="vertical" className="w-full">
        <Alert type="warning" showIcon message={explanation} />
        <FormAlert errors={alerts} />
        <Form form={form} layout="vertical" requiredMark onFinish={(values) => void save(values)} disabled={pending}>
          <Form.Item name="reason" label="Reason" rules={[{ required: true, whitespace: true, message: 'Enter a reason.' }, { max: 500, message: 'Use at most 500 characters.' }]}>
            <Input.TextArea rows={3} maxLength={500} showCount />
          </Form.Item>
        </Form>
      </Space>
    </Modal>
  );
}
