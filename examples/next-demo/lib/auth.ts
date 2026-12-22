import 'server-only';
import { cookies } from 'next/headers';
import { readCookie, type PrincipalRef } from '@sahmati/node';

/**
 * Demo sign-in: a plain cookie holding the user id, so you can switch people in one click.
 * Never do this in a real app: use your auth library's session (Auth.js, Clerk, iron-session...).
 */
export const USER_COOKIE = 'demo_user';

/** The principal for a server component or server action. */
export async function currentPrincipal(): Promise<PrincipalRef | null> {
  const id = (await cookies()).get(USER_COOKIE)?.value;
  return id && /^\d+$/.test(id) ? { type: 'user', id } : null;
}

/** The same, for a route handler's Request. */
export function principalFromRequest(req: Request): PrincipalRef | null {
  const id = readCookie(req.headers.get('cookie'), USER_COOKIE);
  return id && /^\d+$/.test(id) ? { type: 'user', id } : null;
}
