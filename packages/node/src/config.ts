import { SahmatiError, ErrorCode } from './errors.js';

export type Basis = 'consent' | 'legitimate_use';
export type LegitimateUse =
  | 'voluntary' | 'state_benefit' | 'state_function' | 'legal_obligation' | 'court_order'
  | 'medical_emergency' | 'public_health' | 'disaster' | 'employment';

export interface PurposeConfig {
  name: string;
  basis: Basis;
  legitimate_use?: LegitimateUse | null;
  data_items: string[];
  description?: string;
  retention_days?: number | null;
  child_blocked?: boolean;
  child_exemption?: string | null;
  active?: boolean;
}

/** A signed webhook, or a function passed to `createSahmati({ notifiers })` under this name. */
export interface ProcessorNotify {
  webhook?: string;
  /** HMAC secret for `X-Sahmati-Signature`. */
  secret?: string;
  headers?: Record<string, string>;
  /** Seconds (default 15). */
  timeout?: number;
  handler?: string;
}

export interface ProcessorConfig {
  name: string;
  /** Purposes this processor works on: it is listed on `consent.withdrawn` for them. */
  purposes?: string[];
  /** Sent to the processor in its notifications (PN-2). */
  data_items?: string[];
  /** Not used yet: recorded for your own records. */
  contract_has_security_clause?: boolean;
  /** Not used yet: an inactive processor is still listed on `consent.withdrawn`. */
  active?: boolean;
  /**
   * How to tell this processor about withdrawals and erasures (PN-1). Without it, nothing is
   * recorded and your `consent.withdrawn` / `principal.erased` listeners are on their own.
   */
  notify?: ProcessorNotify;
}

/** Settings, same keys as spec/config.md. */
export interface SahmatiConfig {
  contact: string;
  urls: { withdraw: string; rights: string };
  complaint_info: string;
  locale: string;
  purposes: Record<string, PurposeConfig>;
  processors: Record<string, ProcessorConfig>;
  consent: {
    on_failure: 'closed' | 'cache' | 'open';
    cache_ttl_seconds: number;
    /** Not used yet: consent records are kept until you prune them. */
    record_retention_years: number;
  };
  /** Not used yet: mark children with `principals.markChild()`. */
  children: { age_threshold: number };
  requests: {
    response_days: number;
    /** Days an access export is kept after completion; then it reads as `expired` (review 2.4). */
    export_days: number;
    /** Most requests one person may have open at once (R-9). */
    max_open: number;
  };
  retention: {
    log_hold_days: number;
    rules_commencement: string;
    /**
     * Delete Sahmati's own old records after this many days: processing and sharing logs, closed
     * requests other than erasures, sent or failed processor notifications, and ended holds.
     * null (default): keep them. At least `log_hold_days` (Rule 8(3)).
     */
    prune_after_days: number | null;
    inactivity: {
      enabled: boolean;
      /** Not used yet (recorded for the future): Third Schedule class. */
      class: 'ecommerce' | 'gaming' | 'social_media' | null;
      period_days: number;
      notice_hours: number;
    };
  };
  breach: { report_hours: number };
  erasure: { mode: 'anonymise' | 'delete' };
  table_prefix: string;
}

export type DeepPartial<T> = { [K in keyof T]?: T[K] extends object ? (T[K] extends unknown[] ? T[K] : DeepPartial<T[K]>) : T[K] };

export const SPEC_VERSION = '0.2.1';

export const defaults: SahmatiConfig = {
  contact: '',
  urls: { withdraw: '', rights: '' },
  complaint_info: 'If you are not satisfied with our response, you can complain to the Data Protection Board of India.',
  locale: 'en',
  purposes: {},
  processors: {},
  consent: { on_failure: 'closed', cache_ttl_seconds: 60, record_retention_years: 7 },
  children: { age_threshold: 18 },
  requests: { response_days: 30, export_days: 30, max_open: 10 },
  retention: {
    log_hold_days: 365,
    rules_commencement: '2027-05-13',
    prune_after_days: null,
    inactivity: { enabled: false, class: null, period_days: 1095, notice_hours: 48 },
  },
  breach: { report_hours: 72 },
  erasure: { mode: 'anonymise' },
  table_prefix: 'sahmati_',
};

function isPlainObject(v: unknown): v is Record<string, unknown> {
  return typeof v === 'object' && v !== null && !Array.isArray(v);
}

/** Deep merge; arrays are replaced, as in the conformance format. */
export function deepMerge<T>(base: T, over: unknown): T {
  if (!isPlainObject(base) || !isPlainObject(over)) return (over === undefined ? base : over) as T;
  const out: Record<string, unknown> = { ...base };
  for (const [k, v] of Object.entries(over)) {
    out[k] = isPlainObject(v) && isPlainObject(out[k]) ? deepMerge(out[k], v) : v;
  }
  return out as T;
}

export function resolveConfig(input: DeepPartial<SahmatiConfig>): SahmatiConfig {
  return deepMerge(defaults, input);
}

const LEGITIMATE_USES = ['voluntary', 'state_benefit', 'state_function', 'legal_obligation', 'court_order',
  'medical_emergency', 'public_health', 'disaster', 'employment'];

/** Problems with the config, empty when valid (P-1, P-2, R-1, Rule 3, Rule 8). */
export function validateConfig(config: SahmatiConfig): string[] {
  const errors: string[] = [];
  if (!config.contact) errors.push('contact is required (Rule 9).');
  if (!config.urls?.withdraw) errors.push('urls.withdraw is required (Rule 3(c)).');
  if (!config.urls?.rights) errors.push('urls.rights is required (Rule 3(c)).');

  const days = config.requests.response_days;
  if (!Number.isInteger(days) || days < 1 || days > 90) errors.push('requests.response_days must be between 1 and 90 (Rule 14(3)).');
  if (config.retention.log_hold_days < 365) errors.push('retention.log_hold_days must be at least 365 (Rule 8(3)).');
  if (config.retention.inactivity.notice_hours < 48) errors.push('retention.inactivity.notice_hours must be at least 48 (Rule 8(2)).');
  if (config.breach.report_hours < 1 || config.breach.report_hours > 72) errors.push('breach.report_hours must be between 1 and 72 (Rule 7(2)(b)).');
  if (!['closed', 'cache', 'open'].includes(config.consent.on_failure)) errors.push('consent.on_failure must be closed, cache or open.');
  if (!isDate(config.retention.rules_commencement)) errors.push('retention.rules_commencement must be a date like 2027-05-13.');
  const maxOpen = config.requests.max_open;
  if (!Number.isInteger(maxOpen) || maxOpen < 1) errors.push('requests.max_open must be a whole number, at least 1.');
  const exportDays = config.requests.export_days;
  if (!Number.isInteger(exportDays) || exportDays < 1) errors.push('requests.export_days must be a whole number of days, at least 1.');
  const prune = config.retention.prune_after_days;
  if (prune != null && (!Number.isInteger(prune) || prune < Math.max(365, config.retention.log_hold_days))) {
    errors.push('retention.prune_after_days must be empty or a whole number of days, at least retention.log_hold_days (Rule 8(3)).');
  }
  const period = config.retention.inactivity.period_days;
  if (!Number.isInteger(period) || period < 1) errors.push('retention.inactivity.period_days must be a whole number of days, at least 1.');
  if (typeof config.table_prefix !== 'string' || !/^[A-Za-z0-9_]*$/.test(config.table_prefix)) {
    errors.push('table_prefix may only contain letters, digits and underscores.');
  }

  if (!['anonymise', 'delete'].includes(config.erasure?.mode)) errors.push('erasure.mode must be anonymise or delete.');
  const age = config.children?.age_threshold;
  if (typeof age !== 'number' || age < 1 || age > 18) errors.push('children.age_threshold must be between 1 and 18 (s.2(f), s.9(5)).');

  for (const [key, p] of Object.entries(config.purposes)) {
    if (!/^[a-z][a-z0-9_]*$/.test(key)) errors.push(`purposes.${key}: key must be lowercase letters, digits or underscores.`);
    if (!p.name) errors.push(`purposes.${key}.name is required.`);
    if (!p.description) errors.push(`purposes.${key}.description is required (Rule 3(b)(ii)).`);
    if (p.basis === 'consent' && p.legitimate_use) errors.push(`purposes.${key}: a consent purpose has no legitimate_use (P-1).`);
    if (p.basis === 'legitimate_use' && !LEGITIMATE_USES.includes(String(p.legitimate_use))) {
      errors.push(`purposes.${key}: legitimate_use must be one of ${LEGITIMATE_USES.join(', ')} (P-1).`);
    }
    if (p.basis !== 'consent' && p.basis !== 'legitimate_use') errors.push(`purposes.${key}.basis must be consent or legitimate_use.`);
    if (!Array.isArray(p.data_items) || p.data_items.length === 0) errors.push(`purposes.${key}.data_items needs at least one item (P-2).`);
    if (p.child_exemption != null && !/fourth schedule/i.test(String(p.child_exemption))) {
      errors.push(`purposes.${key}.child_exemption must name the Fourth Schedule entry that exempts it, e.g. "Fourth Schedule, Part A, item 4" (Rule 12).`);
    }
    if (p.retention_days != null && (!Number.isInteger(p.retention_days) || p.retention_days < 0)) {
      errors.push(`purposes.${key}.retention_days must be a whole number of days, 0 or more.`);
    }
  }
  for (const [key, p] of Object.entries(config.processors)) {
    for (const purpose of p.purposes ?? []) {
      if (!config.purposes[purpose]) errors.push(`processors.${key}: unknown purpose '${purpose}'.`);
    }
    const n = p.notify;
    if (n != null) {
      if ((n.webhook == null) === (n.handler == null)) errors.push(`processors.${key}.notify needs exactly one of webhook or handler.`);
      if (n.webhook != null && !/^https:\/\/\S+$/.test(String(n.webhook)) && !/^http:\/\/(localhost|127\.0\.0\.1|\[::1\])(:\d+)?(\/\S*)?$/.test(String(n.webhook))) {
        errors.push(`processors.${key}.notify.webhook must be an https:// URL (it carries personal data).`);
      } else if (n.webhook != null && !n.secret) {
        errors.push(`processors.${key}.notify.secret is required: unsigned webhooks can be forged.`);
      }
      if (n.timeout != null && !(Number(n.timeout) > 0)) errors.push(`processors.${key}.notify.timeout must be a positive number of seconds.`);
    }
  }
  return errors;
}

/** A real calendar date in YYYY-MM-DD form. */
function isDate(value: unknown): boolean {
  if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return false;
  const d = new Date(`${value}T00:00:00Z`);
  return !Number.isNaN(d.getTime()) && d.toISOString().slice(0, 10) === value;
}

export function assertValidConfig(config: SahmatiConfig): void {
  const errors = validateConfig(config);
  if (errors.length) throw new SahmatiError(ErrorCode.INVALID_CONFIG, errors.join(' '));
}
