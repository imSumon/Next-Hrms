import { useId, useState, type ReactNode } from 'react';
import { Button, Popover } from 'antd';
import { InfoCircleOutlined } from '@ant-design/icons';

/**
 * UI-CONTEXT-01/02 (D-UI-02): compact contextual information for routine guidance.
 * Opens on hover, keyboard focus or click; a click pins it until focus leaves,
 * Escape is pressed or the user clicks elsewhere. One explicit open state, so the
 * three triggers never cancel each other. Warnings, errors, security notices,
 * blocking conditions and action-required messages must stay visible Alerts.
 */
export function CompactInfo({
  label,
  title,
  children,
  placement = 'bottomLeft',
  testId,
}: {
  label: string;
  title?: string;
  children: ReactNode;
  placement?: 'bottomLeft' | 'bottom' | 'bottomRight' | 'right' | 'top';
  testId?: string;
}) {
  const [hovered, setHovered] = useState(false);
  const [focused, setFocused] = useState(false);
  const [pinned, setPinned] = useState(false);
  const open = hovered || focused || pinned;
  const id = `compact-info-${useId().replace(/:/g, '')}`;

  return (
    <Popover
      open={open}
      trigger={[]}
      placement={placement}
      title={title}
      content={<span id={id} role="tooltip" style={{ display: 'block', maxWidth: 320 }}>{children}</span>}
    >
      <Button
        type="text"
        size="small"
        shape="circle"
        icon={<InfoCircleOutlined />}
        aria-label={label}
        aria-describedby={open ? id : undefined}
        aria-expanded={open}
        data-testid={testId ?? 'compact-info'}
        onMouseEnter={() => setHovered(true)}
        onMouseLeave={() => setHovered(false)}
        onFocus={() => setFocused(true)}
        onBlur={() => {
          setFocused(false);
          setPinned(false);
        }}
        onClick={(event) => {
          event.stopPropagation();
          setPinned(true);
        }}
        onKeyDown={(event) => {
          if (event.key === 'Escape') {
            setPinned(false);
            setHovered(false);
            setFocused(false);
          }
        }}
      />
    </Popover>
  );
}
