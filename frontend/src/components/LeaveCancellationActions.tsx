import { useState } from 'react';
import { Button, Input, Modal, Space } from 'antd';
import { pendingCancellation, requestCancellation, withdrawCancellation, type LeaveRequestDetail } from '../lib/leaveApi';
import { resultMessage } from '../lib/rosterApi';

/**
 * Request cancellation of approved leave, or withdraw a pending cancellation
 * request. The approved leave stays effective until a reviewer approves the
 * cancellation; the server decides who may act.
 */
export function LeaveCancellationActions({ detail, onChanged, onError }: {
  detail: LeaveRequestDetail;
  onChanged: (detail: LeaveRequestDetail, message: string) => void;
  onError: (message: string) => void;
}) {
  const [mode, setMode] = useState<'request' | 'withdraw' | null>(null);
  const [text, setText] = useState('');
  const [busy, setBusy] = useState(false);
  const pending = pendingCancellation(detail);

  if (detail.state !== 'approved') {
    return null;
  }

  async function submit() {
    setBusy(true);
    const result = mode === 'request' ? await requestCancellation(detail.id, text) : pending ? await withdrawCancellation(pending.id, text) : null;
    setBusy(false);
    setMode(null);
    setText('');
    if (result === null) {
      return;
    }
    if (result.status !== 'ok') {
      onError(resultMessage(result));
      return;
    }
    onChanged(result.body, mode === 'request'
      ? 'Cancellation requested. The leave stays approved and deducted until an HR cancellation reviewer decides.'
      : 'The cancellation request was withdrawn. The leave stays approved.');
  }

  return (
    <>
      <Space>
        {pending ? <Button onClick={() => setMode('withdraw')}>Withdraw cancellation request</Button> : <Button danger onClick={() => setMode('request')}>Request cancellation</Button>}
      </Space>
      <Modal
        open={mode !== null}
        title={mode === 'request' ? 'Request cancellation of approved leave' : 'Withdraw cancellation request'}
        okText={mode === 'request' ? 'Request cancellation' : 'Withdraw'}
        okButtonProps={{ disabled: text.trim() === '', loading: busy, danger: mode === 'request' }}
        onOk={() => void submit()}
        onCancel={() => setMode(null)}
      >
        <p className="mb-2 text-sm text-stone-600">{mode === 'request' ? 'An HR cancellation reviewer decides. If approved, the days are restored to the balance. Dates in a finalized attendance period cannot be cancelled.' : 'The leave stays approved.'}</p>
        <Input.TextArea rows={3} value={text} onChange={(event) => setText(event.target.value)} placeholder={mode === 'request' ? 'Reason for cancellation' : 'Reason for withdrawing'} />
      </Modal>
    </>
  );
}
