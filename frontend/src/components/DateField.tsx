import { DatePicker } from 'antd';
import dayjs, { type Dayjs } from 'dayjs';
import type { CSSProperties } from 'react';
import { DISPLAY_DATE_FORMAT, isoDateFromParts, isoDateParts } from '../lib/dateFormat';

type DateFieldProps = {
  value: string | null | undefined;
  onChange: (value: string | null) => void;
  id?: string;
  className?: string;
  style?: CSSProperties;
  disabled?: boolean;
  allowClear?: boolean;
  placeholder?: string;
  status?: 'error' | 'warning';
  size?: 'small' | 'middle' | 'large';
  'aria-label'?: string;
};

/**
 * Date-only input. Shows DD-MM-YYYY and takes and returns ISO YYYY-MM-DD; the
 * value is carried as calendar fields, so no timezone conversion applies. Typed
 * text that is not a real DD-MM-YYYY date is not accepted.
 */
export function DateField({ value, onChange, placeholder = DISPLAY_DATE_FORMAT, ...rest }: DateFieldProps) {
  const parts = isoDateParts(value);
  const picked = parts === null ? null : dayjs(localDate(parts.year, parts.month, parts.day));

  return (
    <DatePicker
      {...rest}
      format={DISPLAY_DATE_FORMAT}
      placeholder={placeholder}
      value={picked}
      onChange={(date: Dayjs | null) => onChange(date !== null && date.isValid() ? isoDateFromParts({ year: date.year(), month: date.month() + 1, day: date.date() }) : null)}
    />
  );
}

function localDate(year: number, month: number, day: number): Date {
  const date = new Date(year, month - 1, day);
  date.setFullYear(year);

  return date;
}
