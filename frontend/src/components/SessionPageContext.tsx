import { createContext, useContext, type ReactNode } from 'react';

export type SessionPageMetadata = {
  title: string;
  extra?: ReactNode;
  info?: string;
};

export type SessionPageContextValue = {
  setPage: (page: SessionPageMetadata) => void;
};

export const SessionPageContext =
  createContext<SessionPageContextValue | null>(null);

export function useSessionPageContext() {
  return useContext(SessionPageContext);
}