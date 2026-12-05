import { useMemo, useRef, useState } from 'react';
import { Select, Space } from 'antd';
import { EmployeeWeeklyOffPanel } from './EmployeeWeeklyOffPanel';
import { ImpactConfirmModal } from './ImpactConfirmModal';
import { fetchEmployeeDirectory, type DirectoryEmployee } from '../lib/employeeDirectoryApi';
import type { ImpactRow } from '../lib/rosterApi';

type Pending = { message: string; impact: ImpactRow[]; retry: () => Promise<void> };

/**
 * UI-GAP-WO-01: the employee weekly-off panel on Attendance Setup, reachable with
 * manage_attendance_setup (the grant its API requires) and no roster grant.
 * Employees are chosen through the company employee directory search.
 */
export function EmployeeWeeklyOffSection() {
  const [options, setOptions] = useState<DirectoryEmployee[]>([]);
  const [known, setKnown] = useState<Map<string, DirectoryEmployee>>(new Map());
  const [selected, setSelected] = useState<string[]>([]);
  const [searching, setSearching] = useState(false);
  const [pending, setPending] = useState<Pending | null>(null);
  const request = useRef(0);

  async function search(query: string): Promise<void> {
    const ticket = ++request.current;
    setSearching(true);
    const result = await fetchEmployeeDirectory(query.trim(), 1);
    if (ticket !== request.current) {
      return;
    }
    setSearching(false);
    if (result.status === 'ok') {
      setOptions(result.page.data);
      setKnown((previous) => {
        const next = new Map(previous);
        result.page.data.forEach((employee) => next.set(employee.id, employee));
        return next;
      });
    }
  }

  const label = useMemo(() => (id: string) => {
    const employee = known.get(id);
    return employee ? `${employee.employee_code} ${employee.display_name}` : id;
  }, [known]);

  return (
    <Space direction="vertical" className="w-full" data-testid="attendance-setup-weekly-off">
      <Select
        mode="multiple"
        showSearch
        allowClear
        className="w-full"
        placeholder="Search and select employees (code or name)"
        aria-label="Employees for weekly off"
        filterOption={false}
        loading={searching}
        value={selected}
        onSearch={(value) => void search(value)}
        onFocus={() => { if (options.length === 0) { void search(''); } }}
        onChange={(values) => setSelected(values as string[])}
        // Selected employees stay listed after a new search, so their chips keep a readable label.
        options={[...options, ...selected.filter((id) => !options.some((employee) => employee.id === id)).map((id) => known.get(id)).filter((employee): employee is DirectoryEmployee => employee !== undefined)]
          .map((employee) => ({ value: employee.id, label: `${employee.employee_code} ${employee.display_name}` }))}
      />
      <EmployeeWeeklyOffPanel selected={selected} employeeLabel={label} onImpact={setPending} onDone={() => setSelected([])} />
      <ImpactConfirmModal
        open={pending !== null}
        message={pending?.message ?? ''}
        impact={pending?.impact ?? []}
        employeeLabel={label}
        onCancel={() => setPending(null)}
        onConfirm={() => {
          const retry = pending?.retry;
          setPending(null);
          if (retry) {
            void retry();
          }
        }}
      />
    </Space>
  );
}
