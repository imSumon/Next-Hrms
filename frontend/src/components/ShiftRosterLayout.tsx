import type { ReactNode } from 'react';
import { AppShell } from './AppShell';

/**
 * UX-02B1: backward-compatible alias. The shell (branding, header, grouped
 * menu, company guard, user menu) now lives in AppShell; existing pages keep
 * importing ShiftRosterLayout with the same props and behaviour.
 */
export function ShiftRosterLayout({ title, info, children }: { title: string; info?: string; children: ReactNode }) {
  return <AppShell title={title} info={info}>{children}</AppShell>;
}
