import { createContext, useContext } from 'react';

export type Role = 'officer' | 'supervisor' | 'hr' | 'admin' | 'auditor';

export interface User {
  username: string;
  display_name: string;
  role: Role;
  employee_id: string | null;
  department: string | null;
  auth_source?: 'local' | 'entra';
}

export const AuthContext = createContext<{ user: User; logout: () => void } | null>(null);

export function useAuth() {
  const ctx = useContext(AuthContext);
  if (!ctx) throw new Error('useAuth outside AuthContext');
  return ctx;
}
