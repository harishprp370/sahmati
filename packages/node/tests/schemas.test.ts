// What the package returns must match the entity schemas in spec/schemas, on every
// database CI runs (SAHMATI_TEST_DB). The spec's own consistency is checked in spec/.
import { readFileSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { Ajv2020, type ErrorObject } from 'ajv/dist/2020.js';
import * as formats from 'ajv-formats';
import { createSahmati } from '../src/index.js';
import { sqliteDb } from './sqlite.js';

const dir = join(import.meta.dirname, '../../../spec/schemas');
const ajv = new Ajv2020({ strict: true, strictRequired: false, allErrors: true, allowUnionTypes: true });
// ajv-formats is CommonJS; under NodeNext its function is on `default`.
const addFormats = (formats as unknown as { default: (a: unknown) => void }).default;
addFormats(ajv);
for (const f of readdirSync(dir).filter((f) => f.endsWith('.json'))) ajv.addSchema(JSON.parse(readFileSync(join(dir, f), 'utf8')), f);

function check(schema: string, value: unknown) {
  // JSON round trip: the schemas describe the JSON form (dates as ISO strings).
  const data = JSON.parse(JSON.stringify(value));
  const validate = ajv.getSchema(schema)!;
  const ok = validate(data);
  expect(ok ? [] : validate.errors!.map((e: ErrorObject) => `${e.instancePath} ${e.message}`), `${schema}: ${JSON.stringify(data)}`).toEqual([]);
}

const config = {
  contact: 'Privacy Desk, privacy@example.test',
  urls: { withdraw: 'https://example.test/c', rights: 'https://example.test/r' },
  purposes: {
    account: { name: 'Account', description: 'Run your account.', basis: 'legitimate_use' as const, legitimate_use: 'voluntary' as const, data_items: ['email'] },
    marketing: { name: 'Marketing', basis: 'consent' as const, data_items: ['email'], description: 'Offers by email.', retention_days: 30 },
  },
};

describe('records match spec/schemas', () => {
  it('config, purposes, notices, consent records, requests and breaches', async () => {
    let now = new Date('2027-06-01T10:00:00Z');
    const s = createSahmati({ db: sqliteDb(), config, clock: { now: () => now }, encryptionKey: 'k' });
    await s.migrate();
    check('config.schema.json', config);
    for (const [key, p] of Object.entries(s.purposes.all())) check('purpose.schema.json', { key, ...p });

    const notice = await s.notices.publish(['marketing']);
    check('notice.schema.json', notice);

    const user = { type: 'user', id: '7' };
    check('consent-record.schema.json', await s.consents.grant(user, 'marketing', { source: 'signup', ip: '203.0.113.9', user_agent: 'test' }));
    check('consent-record.schema.json', await s.consents.deny({ id: 8 }, 'marketing'));
    check('consent-record.schema.json', await s.consents.withdraw(user, 'marketing'));
    for (const r of await s.consents.history(user)) check('consent-record.schema.json', r);

    s.personalData.register('profile', { export: () => ({ email: 'a@example.test' }), erase: async () => [] });
    const access = await s.requests.open(user, 'access', 'session');
    check('data-request.schema.json', access);
    check('data-request.schema.json', await s.requests.complete(access.id));
    const grievance = await s.requests.open(user, 'grievance', 'session', { message: 'Hello' });
    check('data-request.schema.json', await s.requests.reject(grievance.id, 'frivolous', 'Not a grievance'));
    const erasure = await s.requests.open(user, 'erasure', 'otp');
    check('data-request.schema.json', await s.requests.complete(erasure.id));

    const breach = await s.breaches.record({ kind: 'confidentiality', description: 'Public bucket', data_items: ['email'], affected_count: 3 });
    check('breach.schema.json', breach);
    now = new Date(now.getTime() + 3_600_000);
    check('breach.schema.json', await s.breaches.markInitialNotice(breach.id));
    check('breach.schema.json', await s.breaches.markReported(breach.id, { cause: 'Misconfiguration', remediation: 'Locked down' }));
    check('breach.schema.json', await s.breaches.close(breach.id));
  });
});
