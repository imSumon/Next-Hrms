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

export const crystalBlueColors = {
  deepCrystalBlue: '#173E6D',
  crystalBlue: '#285E96',
  blueReflection: '#508CC2',
  brandAccent: '#2879D1',
  workspaceBackground: '#EEF3F9',
  iceBlueHeader: '#E0EDF9',
  frostedWhite: '#F5F9FD',
  primaryText: '#173653',
} as const;
export const crystalBlueEffects = {
  sidebarGradient:
    'linear-gradient(145deg, #508CC2 0%, #2B6098 28%, #173E6D 70%, #28598C 100%)',
  headerBackground: crystalBlueColors.iceBlueHeader,
  headerGradient:
    'linear-gradient(180deg, #FFFFFF 0%, #F3F9FF 18%, #E0EDF9 50%, #D0E1F2 100%)',
  embossedShadow:
    '0 2px 4px rgba(0,0,0,0.04), inset 0 1px 0 rgba(255,255,255,0.8)',
  activeMenuShadow:
    'inset 0 -2px 4px rgba(0,0,0,0.1), 0 1px 0 rgba(255,255,255,0.5)',
  activeMenuBackground: crystalBlueColors.workspaceBackground,
  sidebarEdgeShadow:
    'inset 1px 0 0 rgba(255,255,255,0.24), inset -1px 0 0 rgba(10,45,83,0.35)',
  headerShadow:
    'inset 0 1px 0 rgba(255,255,255,0.65), 0 2px 5px rgba(23,62,109,0.10)',
  edgeReflection:
    '0 0 0 1px rgba(255,255,255,0.15) inset',
  beveledBorder:
    'inset 1px 1px 0 rgba(0,0,0,0.1), 1px 1px 3px rgba(0,0,0,0.05)',
  borderRadius: 8,
  borderRadiusLG: 12,
  transitionDuration: 200,
} as const;
export const crystalBlue = {
  colors: crystalBlueColors,
  effects: crystalBlueEffects,
} as const;