'use server';

import { cookies } from 'next/headers';
import { redirect } from 'next/navigation';
import { USER_COOKIE } from '@/lib/auth';
import { getSahmati } from '@/lib/sahmati';

/** Demo sign-up: creates a user, signs them in and records their newsletter choice. */
export async function signUp(form: FormData): Promise<void> {
  const name = String(form.get('name') ?? '').trim().slice(0, 100);
  const email = String(form.get('email') ?? '').trim().slice(0, 200);
  if (!name || !email) redirect('/?error=missing');

  const s = await getSahmati();
  const user = await s.demoDb.insertInto('users')
    .values({ name, email, phone: null, created_at: new Date().toISOString() })
    .returning('id').executeTakeFirstOrThrow();
  const principal = { type: 'user', id: String(user.id) };

  // The sign-up form showed the marketing notice next to an unticked box: record what they chose.
  if (form.get('marketing') === 'yes') await s.consents.grant(principal, 'marketing', { source: 'signup' });
  else await s.consents.deny(principal, 'marketing', { source: 'signup' });

  (await cookies()).set(USER_COOKIE, String(user.id), { httpOnly: true, sameSite: 'lax', path: '/' });
  redirect('/');
}

/** Demo only: switch to another user without a password. */
export async function switchUser(form: FormData): Promise<void> {
  const id = String(form.get('id') ?? '');
  const jar = await cookies();
  if (/^\d+$/.test(id)) jar.set(USER_COOKIE, id, { httpOnly: true, sameSite: 'lax', path: '/' });
  else jar.delete(USER_COOKIE);
  redirect('/');
}
