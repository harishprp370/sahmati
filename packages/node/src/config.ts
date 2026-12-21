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

export interface ProcessorConfig {
  name: string;
  purposes?: string[];
  data_items?: string[];
  contract_has_security_clause?: boolean;
  active?: boolean;
}

/** Settings, same keys as spec/config.md. */
export interface SahmatiConfig {
  contact: string;
  urls: { withdraw: string; rights: string };
  complaint_info: string;
  locale: string;
  purposes: Record<string, PurposeConfig>;
  processors: Record<string, ProcessorConfig>;
  consent: { on_failure: 'closed' | 'cache' | 'open'; cache_ttl_seconds: number; record_retention_years: number };
  children: { age_threshold: number };
  requests: { response_days: number };
  retention: {
    log_hold_days: number;
    rules_commencement: string;
    inactivity: { enabled: boolean; class: 'ecommerce' | 'gaming' | 'social_media' | null; period_days: number; notice_hours: number };
  };
  breach: { report_hours: number };
  erasure: { mode: 'anonymise' | 'delete' };
  table_prefix: string;
}

export type DeepPartial<T> = { [K in keyof T]?: T[K] extends object ? (T[K] extends unknown[] ? T[K] : DeepPartial<T[K]>) : T[K] };

export const SPEC_VERSION = '0.1.0';

export const defaults: SahmatiConfig = {
  contact: '',
  urls: { withdraw: '', rights: '' },
  complaint_info: 'If you are not satisfied with our response, you can complain to the Data Protection Board of India.',
  locale: 'en',
  purposes: {},
  processors: {},
  consent: { on_failure: 'closed', cache_ttl_seconds: 60, record_retention_years: 7 },
  children: { age_threshold: 18 },
  requests: { response_days: 30 },
  retention: {
    log_hold_days: 365,
    rules_commencement: '2027-05-13',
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

  for (const [key, p] of Object.entries(config.purposes)) {
    if (!p.name) errors.push(`purposes.${key}.name is required.`);
    if (p.basis === 'consent' && p.legitimate_use) errors.push(`purposes.${key}: a consent purpose has no legitimate_use (P-1).`);
    if (p.basis === 'legitimate_use' && !LEGITIMATE_USES.includes(String(p.legitimate_use))) {
      errors.push(`purposes.${key}: legitimate_use must be one of ${LEGITIMATE_USES.join(', ')} (P-1).`);
    }
    if (p.basis !== 'consent' && p.basis !== 'legitimate_use') errors.push(`purposes.${key}.basis must be consent or legitimate_use.`);
    if (!Array.isArray(p.data_items) || p.data_items.length === 0) errors.push(`purposes.${key}.data_items needs at least one item (P-2).`);
  }
  for (const [key, p] of Object.entries(config.processors)) {
    for (const purpose of p.purposes ?? []) {
      if (!config.purposes[purpose]) errors.push(`processors.${key}: unknown purpose '${purpose}'.`);
    }
  }
  return errors;
}

export function assertValidConfig(config: SahmatiConfig): void {
  const errors = validateConfig(config);
  if (errors.length) throw new SahmatiError(ErrorCode.INVALID_CONFIG, errors.join(' '));
}
