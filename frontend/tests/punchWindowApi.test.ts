import assert from 'node:assert/strict';
import { test } from 'node:test';

type Call = { url: string; init: RequestInit };
const calls: Call[] = [];
let next: () => Response = () => new Response('{}', { status: 200 });
globalThis.fetch = (async (url: string, init: RequestInit) => {
  calls.push({ url, init });
  return next();
}) as typeof fetch;

const api = await import('../src/lib/punchWindowApi.ts');

function json(status: number, body: unknown): () => Response {
  return () => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

function lastBody(): Record<string, unknown> {
  return JSON.parse(String(calls[calls.length - 1].init.body)) as Record<string, unknown>;
}

test('importing the module performs no request', () => {
  assert.equal(calls.length, 0);
});

test('preview posts only known fields, drops empty ones and never sends company_id', async () => {
  next = json(200, { verdict: 'PASS', findings: [] });
  const input = { attendance_date: '2026-11-16', shift_id: 'S1', previous_shift_id: null, next_shift_id: undefined, company_id: 'FOREIGN', employee_id: 'E1' };
  const result = await api.previewPunchWindow(input as never);

  assert.equal(result.status, 'ok');
  assert.equal(calls.at(-1)?.url, '/api/attendance/setup/punch-window/preview');
  assert.equal(calls.at(-1)?.init.method, 'POST');
  assert.equal(calls.at(-1)?.init.credentials, 'same-origin');
  assert.deepEqual(lastBody(), { attendance_date: '2026-11-16', shift_id: 'S1' });
});

test('a 409 becomes confirmation_required with both named and id-only rows, and nothing is resubmitted', async () => {
  next = json(409, { message: '2 calculated employee-day(s) would be affected.', requires_confirmation: true, impact: [
    { employee_id: 'E1', work_date: '2026-10-05', generation_kind: 'calculated', employee_code: 'SYN-1', display_name: 'Synthetic One' },
    { employee_id: 'E2', work_date: '2026-10-06', generation_kind: null },
  ] });
  const before = calls.length;
  const input = { opens_at: '07:30', closes_at: '04:00', closes_next_day: true, effective_from: '2026-10-01' };
  const result = await api.savePunchWindowDefault(input);

  assert.equal(calls.length, before + 1, 'exactly one request; no automatic retry');
  assert.equal('confirm_impact' in lastBody(), false);
  assert.equal(result.status, 'confirmation_required');
  if (result.status === 'confirmation_required') {
    assert.deepEqual(result.input, input);
    assert.deepEqual(result.impact.map(api.impactEmployeeLabel), ['SYN-1 Synthetic One', 'E2']);
  }
});

test('an explicit confirmation sends confirm_impact true', async () => {
  next = json(201, { company_name: 'C', punch_window_default: { id: 'D1' }, impact: [], warnings: [] });
  const result = await api.savePunchWindowDefault({ opens_at: '07:30', closes_at: '04:00', closes_next_day: true, effective_from: '2026-10-01', effective_to: null }, { confirmImpact: true });

  assert.equal(result.status, 'ok');
  assert.equal(calls.at(-1)?.url, '/api/attendance/setup/punch-window-defaults');
  assert.deepEqual(lastBody(), { opens_at: '07:30', closes_at: '04:00', closes_next_day: true, effective_from: '2026-10-01', confirm_impact: true });
});

test('401, 403, 404, 422 and other errors map to typed results', async () => {
  const request = { attendance_date: '2026-11-16', shift_id: 'S1' } as const;

  next = json(401, { message: 'Unauthenticated.' });
  assert.deepEqual(await api.previewPunchWindow(request), { status: 'unauthenticated' });

  next = json(403, { message: 'Not allowed for this company.' });
  assert.deepEqual(await api.previewPunchWindow(request), { status: 'forbidden', message: 'Not allowed for this company.' });

  next = json(404, { message: 'Not Found' });
  assert.equal((await api.previewPunchWindow(request)).status, 'not_found');

  next = json(422, { message: 'Invalid.', errors: { shift_id: ['Choose either a shift or a shift version, not both.'] } });
  const invalid = await api.previewPunchWindow(request);
  assert.equal(invalid.status, 'invalid');
  if (invalid.status === 'invalid') {
    assert.equal(invalid.message, 'Choose either a shift or a shift version, not both.');
    assert.deepEqual(invalid.errors, { shift_id: ['Choose either a shift or a shift version, not both.'] });
  }

  next = json(500, {});
  assert.deepEqual(await api.previewPunchWindow(request), { status: 'error', message: api.punchWindowMessages.error });

  next = json(409, { message: 'Unexpected.', impact: [] });
  assert.equal((await api.previewPunchWindow(request)).status, 'error', 'the preview never returns a confirmation request');
});
