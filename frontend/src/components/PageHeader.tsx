import type { ReactNode } from 'react';
import { Breadcrumb, Space, Typography } from 'antd';
import { CompactInfo } from './CompactInfo';

/**
 * UX-02B1: shared page header for real workspace pages: breadcrumbs from the
 * application menu, the page title and an optional action area.
 */
export function PageHeader({ title, breadcrumbs = [], extra, info }: { title: string; breadcrumbs?: string[]; extra?: ReactNode; info?: string }) {
  return (
    <div className="mb-4 flex flex-wrap items-end justify-between gap-3">
      <div className="min-w-0">
        {breadcrumbs.length > 0 ? (
          <Breadcrumb className="mb-1 text-xs" items={[...breadcrumbs, title].map((label) => ({ title: label }))} />
        ) : null}
        <div className="flex items-center gap-1">
          <Typography.Title level={1} className="!mb-0 !text-xl !font-semibold">{title}</Typography.Title>
          {info ? <CompactInfo label={`About ${title}`} title={title} testId="page-info">{info}</CompactInfo> : null}
        </div>
      </div>
      {extra ? <Space wrap>{extra}</Space> : null}
    </div>
  );
}
