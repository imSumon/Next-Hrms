/**
 * ATT-CALC-LOGIC-06: display helpers for single-punch classification. Pure
 * functions with type-only imports, so the plain Node test runner can load
 * them. Devices record no direction: every IN/OUT shown here is inferred or
 * decided, never a device-confirmed direction.
 */
import type { SinglePunchBasis, SinglePunchRule } from './attendanceWorkflowApi';

export const singlePunchRuleOptions: ReadonlyArray<{ value: SinglePunchRule; label: string }> = [
  { value: 'treat_as_in', label: 'Treat a single punch as IN (existing behavior)' },
  { value: 'by_shift_position', label: 'Classify by shift position (recommended for missing-IN recovery)' },
];

/** The stored rule, or the default when the field is absent. */
export function storedSinglePunchRule(value: string | null | undefined): SinglePunchRule {
  return value === 'by_shift_position' ? 'by_shift_position' : 'treat_as_in';
}

const basisLabels: Record<SinglePunchBasis, string> = {
  position_in: 'IN (inferred from shift time)',
  position_out: 'OUT (inferred from shift time)',
  unclassified: 'Unclassified punch — review required',
  out_by_approved_in: 'OUT determined after approved missing-IN request',
  in_by_approved_out: 'IN determined after approved missing-OUT request',
};

/** Null for the existing behaviour (no single-punch classification on this version). */
export function singlePunchBasisLabel(basis: string | null | undefined): string | null {
  return basis !== null && basis !== undefined && basis in basisLabels ? basisLabels[basis as SinglePunchBasis] : null;
}

const missingLabels: Record<string, string> = {
  in: 'Missing IN',
  out: 'Missing OUT',
  in_and_out: 'Missing IN and OUT',
  unclassified: 'Unclassified punch',
  none: 'No missing side',
};

/** Report "missing" value as a readable label; an unknown value is shown as received. */
export function missingSideLabel(value: string | null | undefined): string {
  const key = value ?? '';
  return missingLabels[key] ?? key;
}

type VersionSides = {
  selected_in_event_id: string | null;
  selected_out_event_id: string | null;
  override_in_at: string | null;
  override_out_at: string | null;
  unclassified_event_id?: string | null;
};

/**
 * The side a missing-punch request most likely needs: OUT for an IN-only day,
 * IN for an OUT-only day. Null when the user must choose (unclassified punch,
 * or no side or both sides present).
 */
export function defaultMissingSide(version: VersionSides | null | undefined): 'in' | 'out' | null {
  if (!version || (version.unclassified_event_id ?? null) !== null) {
    return null;
  }
  const hasIn = version.selected_in_event_id !== null || version.override_in_at !== null;
  const hasOut = version.selected_out_event_id !== null || version.override_out_at !== null;
  if (hasIn && !hasOut) {
    return 'out';
  }
  if (hasOut && !hasIn) {
    return 'in';
  }
  return null;
}
