import type { ThemeConfig } from 'antd';

/**
 * Shared visual tokens for the session workspaces, taken from the approved
 * prototype palette (v0.9.57). Product-neutral: no client branding here.
 */
export const hrmsColors = {
  primary: '#2474c6',
  sidebar: '#123b67',
  sidebarDeep: '#0e2f53',
  sidebarText: '#c9d8e8',
  background: '#f4f6fa',
  surface: '#ffffff',
  text: '#172b4d',
  border: '#e1e8f1',
  borderSubtle: '#edf0f4',
} as const;

export const hrmsFontFamily = "Inter, ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif";

export const hrmsTheme: ThemeConfig = {
  token: {
    colorPrimary: hrmsColors.primary,
    colorInfo: hrmsColors.primary,
    colorLink: hrmsColors.primary,
    colorText: hrmsColors.text,
    colorBgLayout: hrmsColors.background,
    colorBgContainer: hrmsColors.surface,
    colorBorder: hrmsColors.border,
    colorBorderSecondary: hrmsColors.borderSubtle,
    fontFamily: hrmsFontFamily,
    borderRadius: 8,
    borderRadiusLG: 12,
  },
  components: {
    Card: { borderRadiusLG: 12 },
    Layout: { siderBg: hrmsColors.sidebar, bodyBg: 'transparent' },
    Menu: {
      darkItemBg: hrmsColors.sidebar,
      darkSubMenuItemBg: hrmsColors.sidebarDeep,
      darkItemColor: hrmsColors.sidebarText,
      darkItemHoverColor: '#ffffff',
      darkItemSelectedBg: hrmsColors.primary,
      darkItemSelectedColor: '#ffffff',
    },
  },
};
