import assert from 'node:assert/strict';
import { test } from 'node:test';

const view = await import('../src/lib/singlePunchView.ts');

test('the stored rule defaults to treat_as_in', () => {
  assert.equal(view.storedSinglePunchRule(undefined), 'treat_as_in');
  assert.equal(view.storedSinglePunchRule(null), 'treat_as_in');
  assert.equal(view.storedSinglePunchRule('something_else'), 'treat_as_in');
  assert.equal(view.storedSinglePunchRule('by_shift_position'), 'by_shift_position');
  assert.deepEqual(view.singlePunchRuleOptions.map((option) => option.value), ['treat_as_in', 'by_shift_position']);
});

test('every basis has a label and null keeps the existing display', () => {
  assert.equal(view.singlePunchBasisLabel('position_in'), 'IN (inferred from shift time)');
  assert.equal(view.singlePunchBasisLabel('position_out'), 'OUT (inferred from shift time)');
  assert.equal(view.singlePunchBasisLabel('unclassified'), 'Unclassified punch — review required');
  assert.equal(view.singlePunchBasisLabel('out_by_approved_in'), 'OUT determined after approved missing-IN request');
  assert.equal(view.singlePunchBasisLabel('in_by_approved_out'), 'IN determined after approved missing-OUT request');
  assert.equal(view.singlePunchBasisLabel(null), null);
  assert.equal(view.singlePunchBasisLabel(undefined), null);
});

test('report missing values are readable and unknown values pass through', () => {
  assert.deepEqual(['in', 'out', 'in_and_out', 'unclassified', 'none'].map(view.missingSideLabel), ['Missing IN', 'Missing OUT', 'Missing IN and OUT', 'Unclassified punch', 'No missing side']);
  assert.equal(view.missingSideLabel('future_value'), 'future_value');
});

test('the default request side is the empty side', () => {
  const base = { selected_in_event_id: null, selected_out_event_id: null, override_in_at: null, override_out_at: null };
  assert.equal(view.defaultMissingSide({ ...base, selected_in_event_id: 'E1' }), 'out');
  assert.equal(view.defaultMissingSide({ ...base, selected_out_event_id: 'E1' }), 'in');
  assert.equal(view.defaultMissingSide({ ...base, override_in_at: '2026-10-07T07:55:00+06:00' }), 'out');
  assert.equal(view.defaultMissingSide({ ...base, unclassified_event_id: 'E1' }), null);
  assert.equal(view.defaultMissingSide(base), null);
  assert.equal(view.defaultMissingSide({ ...base, selected_in_event_id: 'E1', selected_out_event_id: 'E2' }), null);
  assert.equal(view.defaultMissingSide(null), null);
});
