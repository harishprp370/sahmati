import { currentPrincipal } from '@/lib/auth';
import { getSahmati } from '@/lib/sahmati';
import { signUp, switchUser } from './actions';

export const dynamic = 'force-dynamic';

export default async function Home({ searchParams }: { searchParams: Promise<{ error?: string }> }) {
  const s = await getSahmati();
  const principal = await currentPrincipal();
  const users = await s.demoDb.selectFrom('users').select(['id', 'name']).orderBy('id', 'desc').limit(10).execute();
  const notice = await s.notices.current('marketing');
  const { error } = await searchParams;

  return (
    <>
      <h1>Sahmati for Next.js</h1>
      <p className="lead">
        A small shop that follows India&apos;s DPDP Act: consent with notices, a cookie banner, a privacy centre
        where people see and change their choices and make rights requests, and a page that only opens with consent.
      </p>

      <section className="card">
        <h2>Sign up</h2>
        {error === 'missing' && <p className="error">Please give a name and an email.</p>}
        <form action={signUp} className="form">
          <label>Name <input name="name" required maxLength={100} /></label>
          <label>Email <input name="email" type="email" required maxLength={200} /></label>
          <label className="check">
            <input type="checkbox" name="marketing" value="yes" />
            <span>
              Send me the newsletter and offers. We use your name and email for this, and you can withdraw at any time
              in the privacy centre. {notice && <small>(Notice version {notice.version})</small>}
            </span>
          </label>
          <button type="submit">Create account</button>
        </form>
      </section>

      <section className="card">
        <h2>Switch user (demo only)</h2>
        <form action={switchUser} className="row">
          <select name="id" defaultValue={principal?.id ?? ''}>
            <option value="">Guest</option>
            {users.map((u) => <option key={u.id} value={u.id}>{u.name} (#{u.id})</option>)}
          </select>
          <button type="submit">Switch</button>
        </form>
      </section>
    </>
  );
}
