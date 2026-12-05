import { useEffect, useState, type ReactNode } from 'react';
import { Alert, Input, Modal } from 'antd';

/**
 * M3-C: confirmation dialog for every platform change. A reason is mandatory (recorded in
 * the platform audit). The server re-checks permission and rules; its refusal is shown here.
 */
export function PlatformReasonModal({
  open,
  title,
  children,
  confirmLabel,
  danger = false,
  onCancel,
  onConfirm,
}: {
  open: boolean;
  title: string;
  children?: ReactNode;
  confirmLabel: string;
  danger?: boolean;
  onCancel: () => void;
  /** Returns an error message to keep the dialog open, or null when done. */
  onConfirm: (reason: string) => Promise<string | null>;
}) {
  const [reason, setReason] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    if (open) {
      setReason('');
      setError(null);
      setBusy(false);
    }
  }, [open]);

  return (
    <Modal
      open={open}
      title={title}
      okText={confirmLabel}
      okButtonProps={{ danger, disabled: reason.trim() === '', loading: busy }}
      cancelButtonProps={{ disabled: busy }}
      onCancel={onCancel}
      onOk={async () => {
        setBusy(true);
        const message = await onConfirm(reason.trim());
        setBusy(false);
        setError(message);
      }}
      destroyOnClose
    >
      {children}
      <label htmlFor="platform-reason" style={{ display: 'block', marginTop: 12, fontWeight: 600 }}>Reason (required, recorded in the platform audit)</label>
      <Input.TextArea id="platform-reason" rows={3} maxLength={1000} value={reason} onChange={(event) => setReason(event.target.value)} />
      {error ? <Alert style={{ marginTop: 12 }} type="error" showIcon message={error} /> : null}
    </Modal>
  );
}
