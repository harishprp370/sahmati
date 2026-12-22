import type { AddressInfo } from 'node:net';
import express from 'express';
import { createElement } from 'react';
import { createRoot } from 'react-dom/client';
import { act } from 'react';
import { afterAll, beforeAll, beforeEach, describe, expect, it } from 'vitest';
import { createSahmati, type Sahmati } from '../../node/src/index.js';
import { sahmatiRouter } from '../../node/src/express.js';
import { sqliteDb } from '../../node/tests/sqlite.js';
import { defineSahmatiElements, SahmatiClient, type SahmatiBanner, type SahmatiConsents, type SahmatiRequests } from '../src/index.js';
import { ConsentBanner } from '../src/react.js';

// The widgets run in happy-dom and talk to the real @sahmati/node Express router over HTTP.

const config = {
  contact: 'Privacy Desk, privacy@example.test',
  urls: { withdraw: 'https://example.test/c', rights: 'https://example.test/r' },
  purposes: {
    account: { name: 'Account', description: 'Test purpose.', basis: 'legitimate_use' as const, legitimate_use: 'voluntary' as const, data_items: ['email'] },
    marketing: { name: 'Marketing', basis: 'consent' as const, data_items: ['email'], description: 'Offers <img src=x onerror="window.pwned=1">' },
    analytics: { name: 'Analytics', basis: 'consent' as const, data_items: ['device'], description: 'Usage stats.' },
  },
};

let s: Sahmati;
let server: ReturnType<ReturnType<typeof express>['listen']>;
let origin: string;

beforeAll(async () => {
  s = createSahmati({ db: sqliteDb(), config, encryptionKey: 'k' });
  await s.migrate();
  await s.notices.publish(['marketing']);
  await s.notices.publish(['analytics']);
  s.personalData.register('profile', { export: (ref) => ({ email: `u${ref.id}@example.test` }) });
  const app = express();
  app.use((req, _res, next) => {
    const id = req.get('x-user');
    if (id) (req as any).user = { id };
    next();
  });
  app.use('/api/privacy', sahmatiRouter(s, { bannerPurposes: ['analytics'], consentPurposes: ['marketing'], rateLimit: false }));
  await new Promise<void>((r) => (server = app.listen(0, '127.0.0.1', () => r())));
  origin = `http://127.0.0.1:${(server.address() as AddressInfo).port}`;
  (window as any).happyDOM.setURL(origin + '/'); // same origin, so cookies flow like a real site
  defineSahmatiElements();
});
afterAll(() => server?.close());
beforeEach(() => {
  document.body.replaceChildren();
});

async function until<T>(fn: () => T | null | undefined | false, ms = 3000): Promise<T> {
  const end = Date.now() + ms;
  for (;;) {
    const v = fn();
    if (v) return v;
    if (Date.now() > end) throw new Error('timed out waiting');
    await new Promise((r) => setTimeout(r, 15));
  }
}

const shadow = (el: Element) => el.shadowRoot!;
const buttons = (el: Element) => [...shadow(el).querySelectorAll('button')];
const button = (el: Element, text: string) => buttons(el).find((b) => b.textContent === text)!;
const visitorId = () => /sahmati_visitor=([^;]+)/.exec(document.cookie)?.[1];

function mount<T extends HTMLElement>(tag: string, attrs: Record<string, string> = {}, user?: string): T {
  const el = document.createElement(tag) as T;
  for (const [k, v] of Object.entries(attrs)) el.setAttribute(k, v);
  if (user) (el as any).client = new SahmatiClient({ base: '/api/privacy', headers: { 'x-user': user } });
  document.body.append(el);
  return el;
}

describe('<sahmati-banner>', () => {
  it('gives Accept and Reject equal weight and records a rejection for a guest', async () => {
    const el = mount<SahmatiBanner>('sahmati-banner', { api: '/api/privacy' });
    await until(() => el.visible && button(el, 'Reject all'));
    const reject = button(el, 'Reject all');
    const accept = button(el, 'Accept all');
    expect(reject.className).toBe(accept.className); // same style, no nudging
    expect(shadow(el).querySelector('[role=region]')?.getAttribute('aria-labelledby')).toBeTruthy();

    reject.click();
    await until(() => !el.visible);
    expect(el.getAttributeNames().sort()).toEqual(['api']);   // never changes its own attributes (SSR hydration)
    expect(visitorId()).toBeUndefined(); // HttpOnly: page scripts can't read the visitor id

    // A fresh banner on the next page view stays hidden: the choice was remembered via the cookie.
    el.remove();
    const again = mount<SahmatiBanner>('sahmati-banner', { api: '/api/privacy' });
    await until(() => again.state);
    expect(again.visible).toBe(false);
    expect(again.state!.purposes[0]!.state).toBe('denied');

    // "Privacy choices" link: open() shows it again with the current choices.
    again.open();
    await until(() => again.visible && shadow(again).querySelector('input[type=checkbox]'));
    const box = shadow(again).querySelector<HTMLInputElement>('input[type=checkbox]')!;
    expect(box.checked).toBe(false);
    box.click();
    button(again, 'Save choices').click();
    await until(() => again.state?.purposes[0]?.state === 'granted');
    expect(again.visible).toBe(false);
  });

  it('keeps ticks when a notice is opened, and shows the notice as text', async () => {
    const el = mount<SahmatiBanner>('sahmati-banner', { api: '/api/privacy', always: '' });
    await until(() => button(el, 'Choose'));
    button(el, 'Choose').click();
    const box = await until(() => shadow(el).querySelector<HTMLInputElement>('#pick-analytics'));
    if (!box.checked) box.click();
    button(el, 'Read the full notice').click();
    await until(() => shadow(el).querySelector('.notice')?.textContent?.includes('Usage stats.'));
    expect(shadow(el).querySelector<HTMLInputElement>('#pick-analytics')!.checked).toBe(true);
  });
});

describe('<sahmati-consents>', () => {
  it('toggles consent, keeps focus on the switch, and renders API text safely', async () => {
    const el = mount<SahmatiConsents>('sahmati-consents', {}, '10');
    const sw = await until(() => shadow(el).querySelector<HTMLInputElement>('#switch-marketing'));
    expect(sw.getAttribute('role')).toBe('switch');
    expect(sw.checked).toBe(false);
    expect(shadow(el).querySelector('img')).toBeNull(); // the <img> in the description stayed text
    expect(shadow(el).textContent).toContain('Offers <img');

    sw.focus();
    sw.click();
    await until(() => el.overview?.consents[0]?.state === 'granted');
    expect(await s.has({ id: '10' }, 'marketing')).toBe(true);
    expect(shadow(el).activeElement?.id).toBe('switch-marketing');

    shadow(el).querySelector<HTMLInputElement>('#switch-marketing')!.click();
    await until(() => el.overview?.consents[0]?.state === 'withdrawn');
    expect(await s.has({ id: '10' }, 'marketing')).toBe(false);
  });

  it('shows the server error and snaps the switch back (child without guardian)', async () => {
    await s.principals.markChild({ id: '11' });
    const el = mount<SahmatiConsents>('sahmati-consents', {}, '11');
    const errors: string[] = [];
    el.addEventListener('sahmati:error', (e) => errors.push((e as CustomEvent).detail.message));
    const sw = await until(() => shadow(el).querySelector<HTMLInputElement>('#switch-marketing'));
    sw.click();
    await until(() => errors.length);
    expect(errors[0]).toMatch(/parent or guardian/);
    await until(() => !shadow(el).querySelector<HTMLInputElement>('#switch-marketing')!.disabled);
    expect(shadow(el).querySelector<HTMLInputElement>('#switch-marketing')!.checked).toBe(false);
  });

  it('asks to sign in when there is no user', async () => {
    const el = mount<SahmatiConsents>('sahmati-consents', { api: '/api/privacy' });
    await until(() => shadow(el).querySelector('[role=alert]'));
    expect(shadow(el).querySelector('[role=alert]')!.textContent).toMatch(/sign in/i);
    expect(button(el, 'Try again')).toBeTruthy();
  });
});

describe('<sahmati-requests>', () => {
  it('opens an access request (answered at once) and an erasure request', async () => {
    const el = mount<SahmatiRequests>('sahmati-requests', {}, '12');
    const select = await until(() => shadow(el).querySelector<HTMLSelectElement>('#request-type'));
    expect(select.value).toBe('access');
    shadow(el).querySelector<HTMLButtonElement>('#submit')!.click();
    await until(() => el.overview?.requests.length === 1);
    await until(() => shadow(el).textContent?.includes('Download my data'));

    const sel = shadow(el).querySelector<HTMLSelectElement>('#request-type')!;
    sel.value = 'erasure';
    sel.dispatchEvent(new Event('change'));
    shadow(el).querySelector<HTMLButtonElement>('#submit')!.click();
    await until(() => el.overview?.requests.length === 2);
    expect(shadow(el).textContent).toContain('Erase my data');
    expect(shadow(el).textContent).toContain('Reply due');
  });

  it('shows nominee fields for a nomination', async () => {
    const el = mount<SahmatiRequests>('sahmati-requests', {}, '13');
    const sel = await until(() => shadow(el).querySelector<HTMLSelectElement>('#request-type'));
    sel.value = 'nomination';
    sel.dispatchEvent(new Event('change'));
    expect(shadow(el).querySelector('#nominee-name')).not.toBeNull();
    expect(shadow(el).querySelector('#nominee-contact')).not.toBeNull();
  });
});

describe('<sahmati-privacy-centre>', () => {
  it('renders settings, requests and contact from one call; labels can be changed', async () => {
    const el = mount<HTMLElement>('sahmati-privacy-centre', {}, '14');
    (el as any).labels = { consentsTitle: 'आपकी सहमति' };
    const consents = await until(() => shadow(el).querySelector('sahmati-consents'));
    await until(() => shadow(consents).querySelector('#switch-marketing'));
    expect(shadow(consents).textContent).toContain('आपकी सहमति');
    expect(shadow(el).textContent).toContain('privacy@example.test');
    expect(shadow(el).querySelector('sahmati-requests')).not.toBeNull();
  });
});

describe('React', () => {
  it('<ConsentBanner> renders the element and reports changes', async () => {
    const host = document.createElement('div');
    document.body.append(host);
    const changes: unknown[] = [];
    const client = new SahmatiClient({ base: '/api/privacy', headers: { 'x-user': '15' } });
    const root = createRoot(host);
    await act(async () => root.render(createElement(ConsentBanner, { client, position: 'inline', onChange: (d) => changes.push(d) })));
    const el = host.querySelector('sahmati-banner')!;
    expect(el.getAttribute('position')).toBe('inline');
    await until(() => el.shadowRoot && button(el, 'Accept all'));
    button(el, 'Accept all').click();
    await until(() => changes.length);
    expect(await s.has({ id: '15' }, 'analytics')).toBe(true);
    await act(async () => root.unmount());
  });
});
