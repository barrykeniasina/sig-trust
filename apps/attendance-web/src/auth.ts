import { createContext, useContext } from 'react';

/** Built-in role codes; administrators can add more, so any string is possible. */
export type Role = 'officer' | 'supervisor' | 'hr' | 'admin' | 'auditor' | (string & {});
export type Action = 'create' | 'read' | 'update' | 'delete';
/** Whose records the role reaches: only their own, their team, or everyone. */
export type Scope = 'own' | 'team' | 'organisation' | 'all';

export interface User {
  username: string;
  display_name: string;
  role: Role;
  role_name?: string;
  scope?: Scope;
  /** module => actions the role grants (see Roles & permissions). */
  permissions?: Record<string, Action[]> | [];
  /** Both need the permission, the Directory module on for a unit, and that unit in the user's organisation. */
  reporting_access?: 'view' | 'refresh' | null;
  /** Takes approval steps: a supervisor, or in an approval office or team. */
  approver?: boolean;
  supervisor_confirmation?: boolean;
  directory_access?: boolean;
  employee_id: string | null;
  department: string | null;
  /** The Administrator is viewing as this role: the unit it is for. Nothing can be changed. */
  viewing?: string | null;
  auth_source?: 'local' | 'entra';
  application_login?: boolean;
  department_id?: number | null;
  /** Supervisors this user stands in for today (their duties are in permissions). */
  acting_for?: { display_name: string; username: string }[];
}

/** May this user do $action in $module? */
export function may(user: User | null | undefined, module: string, action: Action = 'read'): boolean {
  const grants = user?.permissions;
  if (!grants || Array.isArray(grants)) return false;
  return grants[module]?.includes(action) ?? false;
}

export const AuthContext = createContext<{ user: User; logout: () => void } | null>(null);

export function useAuth() {
  const ctx = useContext(AuthContext);
  if (!ctx) throw new Error('useAuth outside AuthContext');
  const { user } = ctx;
  return { ...ctx, may: (module: string, action: Action = 'read') => may(user, module, action) };
}
