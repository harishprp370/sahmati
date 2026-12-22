// Client for the Sahmati HTTP API (spec/http.md). Works with any Sahmati back end.

export type ConsentState = 'granted' | 'denied' | 'withdrawn' | 'none';

export interface PurposeConsent {
  purpose: string;
  name: string;
  description: string | null;
  data_items: string[];
  state: ConsentState;
  allowed: boolean;
  child_blocked: boolean;
  notice_id: string | null;
}

export interface RequestSummary {
  id: string;
  type: string;
  status: string;
  created_at: string | null;
  due_at: string | null;
  completed_at: string | null;
  rejected_reason: string | null;
  downloadable: boolean;
}

export interface Overview {
  principal: { type: string; id: string };
  is_child: boolean;
  restricted: boolean;
  contact: string;
  consents: PurposeConsent[];
  request_types: string[];
  requests: RequestSummary[];
}

export interface BannerPurpose {
  purpose: string;
  name: string;
  description: string | null;
  data_items: string[];
  state: ConsentState;
  notice_id: string | null;
}

export interface BannerState {
  purposes: BannerPurpose[];
  decided: boolean;
  withdraw_url: string;
}

export interface Notice {
  id: string;
  version: number;
  locale: string;
  purpose_keys: string[];
  data_items: string[];
  body: string;
  published_at: string;
}

export interface ConsentRecord {
  id: string;
  purpose_key: string;
  action: string;
  actor: string;
  source: string | null;
  notice_id: string | null;
  at: string;
}

export interface ClientOptions {
  /** API base, e.g. "/api/privacy" or "https://app.example.in/api/privacy". */
  base?: string;
  /** Extra headers, e.g. { Authorization: `Bearer ${token}` }. */
  headers?: Record<string, string> | (() => Record<string, string>);
  /** fetch credentials mode. Default "same-origin" (sends cookies to your own site). */
  credentials?: RequestCredentials;
  /** Custom fetch (tests, React Native, SSR). */
  fetch?: typeof fetch;
}

/** An API call failed. `code` is the spec error code for 422s (e.g. NO_PUBLISHED_NOTICE). */
export class SahmatiApiError extends Error {
  constructor(public readonly status: number, public readonly code: string | null, message: string) {
    super(message);
    this.name = 'SahmatiApiError';
  }
}

export class SahmatiClient {
  readonly base: string;
  constructor(private options: ClientOptions = {}) {
    this.base = (options.base ?? '/api/privacy').replace(/\/+$/, '');
  }

  overview(): Promise<Overview> {
    return this.call('GET', '/');
  }
  /** `noticeId`: the notice the person was shown, cited by a grant (spec/http.md). */
  setConsent(purpose: string, action: 'grant' | 'withdraw' | 'deny', noticeId?: string | null): Promise<Overview> {
    return this.call('POST', `/consents/${encodeURIComponent(purpose)}`, noticeId ? { action, notice_id: noticeId } : { action });
  }
  history(): Promise<ConsentRecord[]> {
    return this.call('GET', '/history');
  }
  openRequest(type: string, fields: { message?: string; nominee_name?: string; nominee_contact?: string } = {}): Promise<RequestSummary> {
    return this.call('POST', '/requests', { type, ...fields });
  }
  request(id: string): Promise<RequestSummary & { response: Record<string, unknown> | null }> {
    return this.call('GET', `/requests/${encodeURIComponent(id)}`);
  }
  notice(purpose: string): Promise<Notice> {
    return this.call('GET', `/notice/${encodeURIComponent(purpose)}`);
  }
  banner(): Promise<BannerState> {
    return this.call('GET', '/banner');
  }
  /** `noticeIds`: purpose → the notice shown on the banner. */
  saveBanner(choice: 'accept' | 'reject' | 'custom', purposes: string[] = [], noticeIds: Record<string, string> = {}): Promise<BannerState> {
    return this.call('POST', '/banner', Object.keys(noticeIds).length ? { choice, purposes, notice_ids: noticeIds } : { choice, purposes });
  }

  private async call<T>(method: string, path: string, body?: unknown): Promise<T> {
    const headers: Record<string, string> = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
    if (body !== undefined) headers['Content-Type'] = 'application/json';
    const xsrf = readCookie('XSRF-TOKEN'); // Laravel / Angular convention
    if (xsrf && method !== 'GET') headers['X-XSRF-TOKEN'] = xsrf;
    const extra = typeof this.options.headers === 'function' ? this.options.headers() : this.options.headers;
    Object.assign(headers, extra);

    const doFetch = this.options.fetch ?? globalThis.fetch.bind(globalThis);
    const url = path === '/' ? this.base || '/' : this.base + path;
    const res = await doFetch(url, {
      method, headers, credentials: this.options.credentials ?? 'same-origin',
      cache: 'no-store', // personal data: never reuse a cached answer
      body: body === undefined ? undefined : JSON.stringify(body),
    });
    const text = await res.text();
    let data: any = null;
    try {
      data = text ? JSON.parse(text) : null;
    } catch {
      data = null;
    }
    if (!res.ok) {
      const message = (data && typeof data.message === 'string' && data.message) || defaultMessage(res.status);
      throw new SahmatiApiError(res.status, data && typeof data.error === 'string' ? data.error : null, message);
    }
    return data as T;
  }
}

function defaultMessage(status: number): string {
  if (status === 401) return 'Please sign in to continue.';
  if (status === 404) return 'Not found.';
  if (status === 429) return 'Too many attempts. Please wait a minute and try again.';
  return 'Something went wrong. Please try again.';
}

function readCookie(name: string): string | null {
  if (typeof document === 'undefined') return null;
  for (const part of document.cookie.split(';')) {
    const [k, ...v] = part.trim().split('=');
    if (k === name) return decodeURIComponent(v.join('='));
  }
  return null;
}
