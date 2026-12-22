import Link from 'next/link';
import { hasConsent } from '@sahmati/next';
import { currentPrincipal } from '@/lib/auth';
import { getSahmati } from '@/lib/sahmati';

export const dynamic = 'force-dynamic';

// Only shown with consent for "marketing" (and not while an erasure request restricts processing).
export default async function Newsletter() {
  const principal = await currentPrincipal();
  if (!(await hasConsent(getSahmati(), principal, 'marketing'))) {
    return (
      <section className="card">
        <h1>Newsletter</h1>
        <p>{principal ? 'You have not agreed to the newsletter.' : 'Sign up to get the newsletter.'}</p>
        <p>{principal ? <Link href="/privacy">Turn it on in the privacy centre</Link> : <Link href="/">Sign up</Link>}</p>
      </section>
    );
  }
  return (
    <section className="card">
      <h1>This week&apos;s offers</h1>
      <p>You see this because you agreed to the newsletter. Withdraw in the privacy centre and this page closes at once.</p>
    </section>
  );
}
