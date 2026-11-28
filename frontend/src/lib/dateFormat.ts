/**
 * Display rules for dates and timestamps. API values stay ISO: dates as
 * YYYY-MM-DD and timestamps as ISO-8601 with an offset. Date-only values are
 * handled as calendar fields and never converted between timezones.
 */

export const API_DATE_FORMAT = 'YYYY-MM-DD';
export const DISPLAY_DATE_FORMAT = 'DD-MM-YYYY';
export const DISPLAY_DATE_TIME_FORMAT = 'DD-MM-YYYY hh:mm:ss A';
export const DISPLAY_MONTH_FORMAT = 'MMM YYYY';
export const EMPTY_DISPLAY = '—';

const MONTH_NAMES = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const ISO_DATE = /^(\d{4})-(\d{2})-(\d{2})$/;
const ISO_MONTH = /^(\d{4})-(\d{2})$/;
const DISPLAY_DATE = /^(\d{2})-(\d{2})-(\d{4})$/;
const ISO_TIMESTAMP = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})$/;

export type DateParts = { year: number; month: number; day: number };

type FormatDateTimeOptions = { showTimeZone?: boolean };

export function isCalendarDate(year: number, month: number, day: number): boolean {
  if (!Number.isInteger(year) || !Number.isInteger(month) || !Number.isInteger(day) || year < 1 || month < 1 || month > 12 || day < 1) {
    return false;
  }
  const leap = (year % 4 === 0 && year % 100 !== 0) || year % 400 === 0;
  const lengths = [31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];

  return day <= lengths[month - 1];
}

/** Calendar fields of an ISO YYYY-MM-DD value, or null when it is not a real date. */
export function isoDateParts(value: string | null | undefined): DateParts | null {
  const match = ISO_DATE.exec(value ?? '');
  if (match === null) {
    return null;
  }
  const parts = { year: Number(match[1]), month: Number(match[2]), day: Number(match[3]) };

  return isCalendarDate(parts.year, parts.month, parts.day) ? parts : null;
}

export function isoDateFromParts({ year, month, day }: DateParts): string {
  return `${String(year).padStart(4, '0')}-${pad(month)}-${pad(day)}`;
}

/**
 * YYYY-MM-DD as DD-MM-YYYY. Empty values show a dash; any other value is
 * returned unchanged so nothing is hidden.
 */
export function formatDate(value: string | null | undefined): string {
  if (value === null || value === undefined || value === '') {
    return EMPTY_DISPLAY;
  }
  const parts = isoDateParts(value);

  return parts === null ? value : `${pad(parts.day)}-${pad(parts.month)}-${String(parts.year).padStart(4, '0')}`;
}

/** YYYY-MM as a short month and year, for example Oct 2026. */
export function formatMonth(value: string | null | undefined): string {
  if (value === null || value === undefined || value === '') {
    return EMPTY_DISPLAY;
  }
  const match = ISO_MONTH.exec(value);
  const month = match === null ? 0 : Number(match[2]);
  if (match === null || month < 1 || month > 12) {
    return value;
  }

  return `${MONTH_NAMES[month - 1]} ${match[1]}`;
}

/** Strict DD-MM-YYYY input as YYYY-MM-DD, or null when it is not a real date in that exact form. */
export function parseDisplayDate(text: string | null | undefined): string | null {
  const match = DISPLAY_DATE.exec((text ?? '').trim());
  if (match === null) {
    return null;
  }
  const parts = { year: Number(match[3]), month: Number(match[2]), day: Number(match[1]) };

  return isCalendarDate(parts.year, parts.month, parts.day) ? isoDateFromParts(parts) : null;
}

/**
 * An ISO-8601 timestamp with an offset as DD-MM-YYYY hh:mm:ss AM/PM in the given
 * timezone, followed by the timezone name unless showTimeZone is false. A value
 * without an offset, or a missing or unknown timezone, is returned unchanged:
 * the time is never guessed.
 */
export function formatDateTime(value: string | null | undefined, timeZone: string | null | undefined, options: FormatDateTimeOptions = {}): string {
  if (value === null || value === undefined || value === '') {
    return EMPTY_DISPLAY;
  }
  if (!ISO_TIMESTAMP.test(value) || timeZone === null || timeZone === undefined || timeZone === '') {
    return value;
  }
  const instant = new Date(value);
  if (Number.isNaN(instant.getTime())) {
    return value;
  }
  let fields: Record<string, string>;
  try {
    fields = Object.fromEntries(
      new Intl.DateTimeFormat('en-GB', {
        timeZone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        hourCycle: 'h23',
      })
        .formatToParts(instant)
        .map((part) => [part.type, part.value]),
    );
  } catch {
    return value;
  }
  const hour = Number(fields.hour);
  const text = `${fields.day}-${fields.month}-${fields.year} ${pad(hour % 12 === 0 ? 12 : hour % 12)}:${fields.minute}:${fields.second} ${hour < 12 ? 'AM' : 'PM'}`;

  return options.showTimeZone === false ? text : `${text} (${timeZone})`;
}

function pad(value: number): string {
  return String(value).padStart(2, '0');
}
