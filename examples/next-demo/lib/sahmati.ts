import 'server-only';
import { createSahmati, type Sahmati } from '@sahmati/node';
import { sahmatiSingleton } from '@sahmati/next';
import type { Kysely } from 'kysely';
import { type DemoDatabase, openDb } from './db';

/**
 * One Sahmati instance per server process (kept across hot reloads in `next dev`).
 * Everything here is the same as in a real app except the demo data at the bottom.
 */
function create(): DemoSahmati {
  const db = openDb();
  const s = createSahmati({
    db,
    // In production: a long random secret from the environment (SAHMATI_KEY), never in code.
    encryptionKey: process.env.SAHMATI_KEY ?? 'demo-only-not-secret',
    config: {
      contact: 'Privacy Desk, Demo Shop, privacy@demo.test, +91-00000-00000',
      urls: { withdraw: 'http://localhost:3100/privacy', rights: 'http://localhost:3100/privacy' },
      purposes: {
        account: {
          name: 'Your account', basis: 'legitimate_use', legitimate_use: 'voluntary',
          data_items: ['name', 'email', 'phone'], description: 'Create and run your account, and contact you about it.',
        },
        marketing: {
          name: 'Newsletter and offers', basis: 'consent', data_items: ['name', 'email'],
          description: 'Send you our newsletter and occasional offers.', retention_days: 30,
        },
        analytics: {
          name: 'Personalised recommendations', basis: 'consent', data_items: ['browsing history'],
          description: 'Track what you view to recommend products.', child_blocked: true,
        },
      },
      processors: {
        mailer: { name: 'Example Mail Co', purposes: ['marketing'], data_items: ['name', 'email'], contract_has_security_clause: true },
      },
    },
  });

  // Where personal data lives, so access and erasure requests reach it.
  s.personalData.register('users', {
    principalType: 'user',
    export: (ref) => db.selectFrom('users').select(['name', 'email', 'phone', 'created_at']).where('id', '=', Number(ref.id)).execute(),
    erase: async (ref, skip) => {
      const resource = `users/${ref.id}`;
      if (await skip(resource)) return [];
      await db.updateTable('users').set({ name: 'Deleted user', email: `deleted-${ref.id}@invalid`, phone: null }).where('id', '=', Number(ref.id)).execute();
      return [resource];
    },
  });

  return Object.assign(s, { demoDb: db });
}

export type DemoSahmati = Sahmati & { demoDb: Kysely<DemoDatabase> };

/**
 * The app's Sahmati instance, created on first use (not at import, so `next build` never opens the
 * database) and kept across hot reloads. Also runs the demo setup once.
 */
export function getSahmati(): Promise<DemoSahmati> {
  return sahmatiSingleton(create, { key: 'demo' }).then(async (s) => {
    const demo = s as DemoSahmati;
    const g = globalThis as { __demoSetup?: Promise<void> };
    g.__demoSetup ??= setup(demo);
    await g.__demoSetup;
    return demo;
  });
}

/** Demo setup: the users table and a first version of each notice. A real app uses its own migrations. */
async function setup(s: DemoSahmati): Promise<void> {
  await s.demoDb.schema.createTable('users').ifNotExists()
    .addColumn('id', 'integer', (c) => c.primaryKey().autoIncrement())
    .addColumn('name', 'text', (c) => c.notNull())
    .addColumn('email', 'text', (c) => c.notNull())
    .addColumn('phone', 'text')
    .addColumn('created_at', 'text', (c) => c.notNull())
    .execute();
  for (const purpose of ['marketing', 'analytics']) {
    if (!(await s.notices.current(purpose))) await s.notices.publish([purpose]);
  }
}
