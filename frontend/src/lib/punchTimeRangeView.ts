/**
 * ATT-WINDOW-02B-3C-2: display and form-state helpers for the Attendance Punch
 * Time Range tab. Pure functions only: no request, no runtime import, so the
 * plain Node test runner can load this module.
 *
 * Nothing here calculates which punches count. Ranges are shown as stored, and
 * every save is decided by the server (validation, coverage, impact, audit).
 */
import type { AttendanceSetupShiftVersion, PunchWindowDefaultRow } from './attendanceWorkflowApi';

export type PunchTimeRangeDraft = {
  opens_at: string;
  closes_at: string;
  closes_next_day: boolean;
  effective_from: string;
  effective_to: string;
};

export type RangeHistoryState = 'in_force' | 'scheduled' | 'ended';

/** HH:MM from HH:MM or HH:MM:SS; anything else is returned unchanged. */
export function clock(value: string | null | undefined): string {
  const text = (value ?? '').trim();
  return /^\d{2}:\d{2}(:\d{2})?$/.test(text) ? text.slice(0, 5) : text;
}

/** "07:30 to 04:00 next day" / "06:00 to 23:00 same day". */
export function describeRange(row: Pick<PunchWindowDefaultRow, 'opens_at' | 'closes_at' | 'closes_next_day'>): string {
  return `${clock(row.opens_at)} to ${clock(row.closes_at)} ${row.closes_next_day ? 'next day' : 'same day'}`;
}

/** Today's date (YYYY-MM-DD) in the company timezone; the browser date when the timezone is unknown. */
export function todayIn(timezone: string | null | undefined, now: Date = new Date()): string {
  try {
    if (timezone) {
      return new Intl.DateTimeFormat('en-CA', { timeZone: timezone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(now);
    }
  } catch {
    // An unknown timezone falls back to the browser date below.
  }
  const pad = (part: number) => String(part).padStart(2, '0');
  return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
}

export function historyState(row: Pick<PunchWindowDefaultRow, 'effective_from' | 'effective_to'>, today: string): RangeHistoryState {
  if (row.effective_from !== null && row.effective_from > today) {
    return 'scheduled';
  }
  if (row.effective_to !== null && row.effective_to < today) {
    return 'ended';
  }
  return 'in_force';
}

/** The stored row in force on the date, or null. Rows never overlap (enforced by the server and the database). */
export function rangeOn<T extends Pick<PunchWindowDefaultRow, 'effective_from' | 'effective_to'>>(rows: readonly T[], date: string): T | null {
  return rows.find((row) => historyState(row, date) === 'in_force') ?? null;
}

/** Rows that start after the date, earliest first. */
export function scheduledAfter<T extends Pick<PunchWindowDefaultRow, 'effective_from' | 'effective_to'>>(rows: readonly T[], date: string): T[] {
  return rows.filter((row) => historyState(row, date) === 'scheduled').sort((a, b) => String(a.effective_from).localeCompare(String(b.effective_from)));
}

/** A new-range draft that starts from the range in force (times only); the Applicable From date is always chosen by HR. */
export function draftFrom(row: Pick<PunchWindowDefaultRow, 'opens_at' | 'closes_at' | 'closes_next_day'> | null): PunchTimeRangeDraft {
  return {
    opens_at: row === null ? '' : clock(row.opens_at),
    closes_at: row === null ? '' : clock(row.closes_at),
    closes_next_day: row === null ? false : row.closes_next_day,
    effective_from: '',
    effective_to: '',
  };
}

export function isDirty(draft: PunchTimeRangeDraft, base: PunchTimeRangeDraft): boolean {
  return draft.opens_at !== base.opens_at
    || draft.closes_at !== base.closes_at
    || draft.closes_next_day !== base.closes_next_day
    || draft.effective_from.trim() !== base.effective_from.trim()
    || draft.effective_to.trim() !== base.effective_to.trim();
}

/**
 * Early feedback only, mirroring the server's own messages for required fields
 * and the stored shape rule. The server still validates every save, and its
 * answer is always shown.
 */
export function draftProblems(draft: PunchTimeRangeDraft): Partial<Record<keyof PunchTimeRangeDraft, string>> {
  const problems: Partial<Record<keyof PunchTimeRangeDraft, string>> = {};
  const opens = clock(draft.opens_at);
  const closes = clock(draft.closes_at);
  if (opens === '') {
    problems.opens_at = 'Accept Punches From is required.';
  }
  if (closes === '') {
    problems.closes_at = 'Accept Punches Until is required.';
  }
  if (opens !== '' && closes !== '') {
    if (draft.closes_next_day && closes >= opens) {
      problems.closes_at = 'A range that ends the next day must end earlier than it starts.';
    } else if (!draft.closes_next_day && closes <= opens) {
      problems.closes_at = 'A same-day range must end after it starts. Mark it as ending the next day if it ends after midnight.';
    }
  }
  if (draft.effective_from.trim() === '') {
    problems.effective_from = 'Applicable From is required.';
  }
  if (draft.effective_to.trim() !== '' && draft.effective_from.trim() !== '' && draft.effective_to < draft.effective_from) {
    problems.effective_to = 'Applicable Until must be on or after Applicable From.';
  }
  return problems;
}

/** The request body for savePunchWindowDefault: an empty Applicable Until is left out (open-ended). */
export function draftInput(draft: PunchTimeRangeDraft): { opens_at: string; closes_at: string; closes_next_day: boolean; effective_from: string; effective_to?: string } {
  const input: { opens_at: string; closes_at: string; closes_next_day: boolean; effective_from: string; effective_to?: string } = {
    opens_at: clock(draft.opens_at),
    closes_at: clock(draft.closes_at),
    closes_next_day: draft.closes_next_day,
    effective_from: draft.effective_from.trim(),
  };
  if (draft.effective_to.trim() !== '') {
    input.effective_to = draft.effective_to.trim();
  }
  return input;
}

/** Shift-Specific Punch Time for one shift version, as stored. Null margins mean the company range applies. */
export function shiftPunchTimeLabel(version: Pick<AttendanceSetupShiftVersion, 'punch_before_start_minutes' | 'punch_after_end_minutes'>): string {
  const before = version.punch_before_start_minutes ?? null;
  const after = version.punch_after_end_minutes ?? null;
  if (before === null && after === null) {
    return 'Company range applies';
  }
  const start = before === null ? 'from shift start' : `${before} min before start`;
  const end = after === null ? 'until shift end' : `${after} min after end`;
  return `${start} / ${end}`;
}

export function correctionFieldsLabel(value: string | null | undefined): string {
  const text = (value ?? '').trim();
  if (text === '') {
    return 'No correction allowed';
  }
  return text === 'status_code' ? 'Status code may be corrected' : text;
}
