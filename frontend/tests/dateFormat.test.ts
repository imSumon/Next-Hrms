import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  EMPTY_DISPLAY,
  formatDate,
  formatDateTime,
  formatMonth,
  isCalendarDate,
  isoDateFromParts,
  isoDateParts,
  parseDisplayDate,
} from '../src/lib/dateFormat.ts';

test('formatDate shows ISO dates as DD-MM-YYYY', () => {
  assert.equal(formatDate('2026-10-20'), '20-10-2026');
  assert.equal(formatDate('2026-01-05'), '05-01-2026');
  assert.equal(formatDate('2024-02-29'), '29-02-2024');
});

test('formatDate leaves values that are not real ISO dates unchanged', () => {
  assert.equal(formatDate('2026-02-29'), '2026-02-29');
  assert.equal(formatDate('2026-04-31'), '2026-04-31');
  assert.equal(formatDate('2026-10-20T00:00:00+06:00'), '2026-10-20T00:00:00+06:00');
  assert.equal(formatDate('20-10-2026'), '20-10-2026');
});

test('empty values show a dash', () => {
  for (const empty of [null, undefined, '']) {
    assert.equal(formatDate(empty), EMPTY_DISPLAY);
    assert.equal(formatMonth(empty), EMPTY_DISPLAY);
    assert.equal(formatDateTime(empty, 'Asia/Dhaka'), EMPTY_DISPLAY);
  }
  assert.equal(parseDisplayDate(null), null);
  assert.equal(parseDisplayDate(''), null);
  assert.equal(isoDateParts(null), null);
});

test('calendar dates follow leap-year rules', () => {
  assert.equal(isCalendarDate(2024, 2, 29), true);
  assert.equal(isCalendarDate(2000, 2, 29), true);
  assert.equal(isCalendarDate(2026, 2, 29), false);
  assert.equal(isCalendarDate(1900, 2, 29), false);
  assert.equal(isCalendarDate(2026, 4, 31), false);
  assert.equal(isCalendarDate(2026, 12, 31), true);
  assert.equal(isCalendarDate(2026, 13, 1), false);
  assert.equal(isCalendarDate(2026, 0, 10), false);
  assert.equal(isCalendarDate(2026, 1, 0), false);
});

test('parseDisplayDate accepts only real DD-MM-YYYY dates', () => {
  assert.equal(parseDisplayDate('20-10-2026'), '2026-10-20');
  assert.equal(parseDisplayDate('09-11-2026'), '2026-11-09');
  assert.equal(parseDisplayDate('29-02-2024'), '2024-02-29');
  assert.equal(parseDisplayDate(' 20-10-2026 '), '2026-10-20');
  for (const rejected of ['29-02-2026', '31-04-2026', '32-01-2026', '00-01-2026', '10-13-2026', '2026-10-20', '9-10-2026', '20/10/2026', '20-10-26', '20-10-2026 10:00']) {
    assert.equal(parseDisplayDate(rejected), null, rejected);
  }
});

test('ISO date parts round-trip without any timezone step', () => {
  assert.deepEqual(isoDateParts('2026-10-20'), { year: 2026, month: 10, day: 20 });
  assert.equal(isoDateFromParts({ year: 2026, month: 1, day: 5 }), '2026-01-05');
  assert.equal(isoDateParts('2026-02-30'), null);
});

test('formatMonth shows a short month and year', () => {
  assert.equal(formatMonth('2026-10'), 'Oct 2026');
  assert.equal(formatMonth('2026-01'), 'Jan 2026');
  assert.equal(formatMonth('2026-13'), '2026-13');
  assert.equal(formatMonth('Oct 2026'), 'Oct 2026');
});

test('formatDateTime converts UTC to the company timezone with a 12-hour clock', () => {
  assert.equal(formatDateTime('2026-11-08T16:19:54+00:00', 'Asia/Dhaka'), '08-11-2026 10:19:54 PM (Asia/Dhaka)');
  assert.equal(formatDateTime('2026-11-08T16:19:54Z', 'Asia/Dhaka', { showTimeZone: false }), '08-11-2026 10:19:54 PM');
  assert.equal(formatDateTime('2026-10-20T06:00:00Z', 'Asia/Dhaka'), '20-10-2026 12:00:00 PM (Asia/Dhaka)');
  assert.equal(formatDateTime('2026-10-20T01:00:00+06:00', 'UTC'), '19-10-2026 07:00:00 PM (UTC)');
  assert.equal(formatDateTime('2026-10-20T10:15:30.123456+06:00', 'Asia/Dhaka'), '20-10-2026 10:15:30 AM (Asia/Dhaka)');
});

test('formatDateTime moves the date across midnight in the company timezone', () => {
  assert.equal(formatDateTime('2026-10-19T18:00:00Z', 'Asia/Dhaka'), '20-10-2026 12:00:00 AM (Asia/Dhaka)');
  assert.equal(formatDateTime('2026-10-19T17:59:59Z', 'Asia/Dhaka'), '19-10-2026 11:59:59 PM (Asia/Dhaka)');
  assert.equal(formatDateTime('2026-12-31T18:30:00Z', 'Asia/Dhaka'), '01-01-2027 12:30:00 AM (Asia/Dhaka)');
});

test('formatDateTime follows daylight-saving changes of the given timezone', () => {
  assert.equal(formatDateTime('2026-03-08T06:30:00Z', 'America/New_York'), '08-03-2026 01:30:00 AM (America/New_York)');
  assert.equal(formatDateTime('2026-03-08T07:30:00Z', 'America/New_York'), '08-03-2026 03:30:00 AM (America/New_York)');
});

test('formatDateTime never guesses a missing offset or timezone', () => {
  assert.equal(formatDateTime('2026-10-20T10:00:00', 'Asia/Dhaka'), '2026-10-20T10:00:00');
  assert.equal(formatDateTime('2026-10-20 10:00:00', 'Asia/Dhaka'), '2026-10-20 10:00:00');
  assert.equal(formatDateTime('2026-10-20T10:00:00+06:00', null), '2026-10-20T10:00:00+06:00');
  assert.equal(formatDateTime('2026-10-20T10:00:00+06:00', undefined), '2026-10-20T10:00:00+06:00');
  assert.equal(formatDateTime('2026-10-20T10:00:00+06:00', 'Mars/Olympus'), '2026-10-20T10:00:00+06:00');
  assert.equal(formatDateTime('2026-10-20', 'Asia/Dhaka'), '2026-10-20');
});
