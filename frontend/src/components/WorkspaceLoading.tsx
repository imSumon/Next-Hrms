import { Skeleton } from 'antd';

export function WorkspaceLoading() {
  return (
    <section
      role="status"
      aria-live="polite"
      aria-busy="true"
      aria-label="Loading workspace"
      className="min-h-[360px] space-y-4"
    >
      <div className="rounded-xl bg-white p-5 shadow-sm">
        <Skeleton active={false} paragraph={{ rows: 2 }} />
      </div>
      <div className="rounded-xl bg-white p-5 shadow-sm">
        <Skeleton active={false} paragraph={{ rows: 6 }} />
      </div>
    </section>
  );
}