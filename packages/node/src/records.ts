import type { Selectable } from 'kysely';
import type * as T from './db/schema.js';
import { isoOut, parseJson } from './support.js';

// Rows as the spec names them: JSON parsed, booleans as booleans, dates as ISO strings.

const dates = <R extends Record<string, unknown>>(row: R, keys: string[]): R => {
  const out: Record<string, unknown> = { ...row };
  for (const k of keys) if (k in out) out[k] = isoOut(out[k] as string | null);
  return out as R;
};
const BASE = ['created_at', 'updated_at'];

export type Notice = Omit<Selectable<T.NoticeTable>, 'purpose_keys' | 'data_items' | 'scope_hash'> & { purpose_keys: string[]; data_items: string[] };
export const notice = ({ scope_hash: _, ...r }: Selectable<T.NoticeTable>): Notice =>
  dates({ ...r, purpose_keys: parseJson(r.purpose_keys, []), data_items: parseJson(r.data_items, []) }, [...BASE, 'published_at']);

export type Consent = Selectable<T.ConsentTable>;
export const consent = (r: Selectable<T.ConsentTable>): Consent => dates({ ...r }, [...BASE, 'at']);

export type PrincipalState = Omit<Selectable<T.PrincipalStateTable>, 'is_child'> & { is_child: boolean };
export const principalState = (r: Selectable<T.PrincipalStateTable>): PrincipalState =>
  dates({ ...r, is_child: Boolean(r.is_child), erasure_generation: Number(r.erasure_generation ?? 0) },
    [...BASE, 'restricted_at', 'anonymised_at', 'last_activity_at', 'notified_inactivity_at', 'inactivity_erased_at']);

export type Guardian = Selectable<T.GuardianTable>;
export const guardian = (r: Selectable<T.GuardianTable>): Guardian => dates({ ...r }, [...BASE, 'verified_at']);

export type Nominee = Selectable<T.NomineeTable>;
export const nominee = (r: Selectable<T.NomineeTable>): Nominee => dates({ ...r }, [...BASE, 'added_at', 'revoked_at']);

export type DataRequest = Omit<Selectable<T.DataRequestTable>, 'details' | 'response' | 'progress'> & {
  details: Record<string, unknown> | null;
  response: Record<string, any> | null;
  /** Erasure progress per source (R-3). */
  progress: { sources: Record<string, { status: 'done' | 'failed'; error?: string; at: string }> } | null;
  /**
   * Access requests: the stored export is `available`, was `erased`, or is `unreadable` (written
   * with an encryption key that is no longer configured). Null for other requests or no export.
   */
  export_state: 'available' | 'erased' | 'expired' | 'unreadable' | null;
};
export const dataRequest = (r: Selectable<T.DataRequestTable>): DataRequest =>
  dates({ ...r, details: parseJson(r.details, null), response: parseJson(r.response, null), progress: parseJson(r.progress, null), export_state: null },
    [...BASE, 'due_at', 'overdue_notified_at', 'completed_at']);

export type Hold = Omit<Selectable<T.HoldTable>, 'scope'> & { scope: string[] | null };
export const hold = (r: Selectable<T.HoldTable>): Hold => dates({ ...r, scope: parseJson(r.scope, null) }, [...BASE, 'until']);

export type ProcessingLog = Omit<Selectable<T.ProcessingLogTable>, 'fields'> & { fields: string[] | null };
export const processingLog = (r: Selectable<T.ProcessingLogTable>): ProcessingLog =>
  dates({ ...r, fields: parseJson(r.fields, null) }, [...BASE, 'at']);

export type SharingLog = Omit<Selectable<T.SharingLogTable>, 'data_items'> & { data_items: string[] };
export const sharingLog = (r: Selectable<T.SharingLogTable>): SharingLog =>
  dates({ ...r, data_items: parseJson(r.data_items, []) }, [...BASE, 'at']);

export type Breach = Omit<Selectable<T.BreachTable>, 'data_items'> & { data_items: string[] | null };
export const breach = (r: Selectable<T.BreachTable>): Breach =>
  dates({ ...r, data_items: parseJson(r.data_items, null) },
    [...BASE, 'aware_at', 'occurred_at', 'initial_notice_at', 'report_due_at', 'extension_until', 'reported_at', 'due_soon_notified_at', 'overdue_notified_at']);

export type BreachNotification = Omit<Selectable<T.BreachNotificationTable>, 'content'> & { content: Record<string, string> };
export const breachNotification = (r: Selectable<T.BreachNotificationTable>): BreachNotification =>
  dates({ ...r, content: parseJson(r.content, {}) }, [...BASE, 'sent_at']);

export type NoticeDelivery = Selectable<T.NoticeDeliveryTable>;
export const noticeDelivery = (r: Selectable<T.NoticeDeliveryTable>): NoticeDelivery => dates({ ...r }, [...BASE, 'sent_at', 'acknowledged_at']);
