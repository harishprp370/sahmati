import type { Metadata } from 'next';
import Link from 'next/link';
import type { ReactNode } from 'react';
import { currentPrincipal } from '@/lib/auth';
import { getSahmati } from '@/lib/sahmati';
import { trackActivity } from '@sahmati/next';
import { ConsentBanner } from './components/widgets';
import './globals.css';

export const metadata: Metadata = { title: 'Demo Shop: Sahmati for Next.js' };
export const dynamic = 'force-dynamic';

export default async function RootLayout({ children }: { children: ReactNode }) {
  const principal = await currentPrincipal();
  const s = await getSahmati();
  // Inactivity erasure (Third Schedule) counts from the last visit.
  await trackActivity(s, principal);
  const user = principal ? await s.demoDb.selectFrom('users').select(['name']).where('id', '=', Number(principal.id)).executeTakeFirst() : null;

  return (
    <html lang="en">
      <body>
        <header>
          <Link href="/" className="brand">Demo Shop</Link>
          <nav>
            <Link href="/">Home</Link>
            <Link href="/newsletter">Newsletter</Link>
            <Link href="/privacy">Privacy centre</Link>
          </nav>
          <span className="who">{user ? `Signed in as ${user.name}` : 'Guest'}</span>
        </header>
        <main>{children}</main>
        <footer>
          Sahmati demo for Next.js. Not legal advice. <a href="https://github.com/harishprp370/sahmati">Source</a>
        </footer>
        {/* Asks guests and signed-in people about the "analytics" purpose until they choose. */}
        <ConsentBanner api="/api/privacy" />
      </body>
    </html>
  );
}
