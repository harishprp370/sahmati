
// Timestamps are ISO 8601 UTC strings; JSON is stored as text; booleans as 0/1.
// That keeps behaviour identical on Postgres, MySQL and SQLite.

interface Base {
  id: string;
  created_at: string;
  updated_at: string;
}
interface Principal {
  principal_type: string;
  principal_id: string;
}

export interface PurposeTable extends Base {
  key: string; name: string; basis: string; legitimate_use: string | null; data_items: string;
  description: string | null; retention_days: number | null; child_blocked: number; child_exemption: string | null; active: number;
}
export interface NoticeTable extends Base {
  purpose_keys: string; version: number; locale: string; body: string; data_items: string;
  withdraw_url: string; rights_url: string; complaint_info: string; contact: string; published_at: string | null;
  /** sha256 of locale + purpose keys: unique with version (schema step 7). Null only before step 7 ran. */
  scope_hash: string | null;
}
export interface ConsentTable extends Base, Principal {
  purpose_key: string; notice_id: string | null; action: string; actor: string; actor_ref: string | null;
  source: string | null; ip: string | null; user_agent: string | null; at: string;
  /** 1, 2, 3 … per person and purpose, unique: orders the records (C-3) and guards concurrent writes. Null on rows from before schema step 8. */
  seq: number | null;
}
export interface PrincipalStateTable extends Base, Principal {
  is_child: number; restricted_at: string | null; anonymised_at: string | null;
  last_activity_at: string | null; notified_inactivity_at: string | null;
  /** Set when the inactivity rule (H-5) erased the person; never cleared by activity. */
  inactivity_erased_at?: string | null;
  /** Counts erasures started for the person; erase-once (H-6) is per erasure. */
  erasure_generation?: number;
}
export interface GuardianTable extends Base, Principal {
  guardian_type: string; guardian_id: string; kind: string; verification_method: string;
  verification_ref: string | null; verified_at: string | null;
}
export interface NomineeTable extends Base, Principal {
  name: string; contact: string; added_at: string; revoked_at: string | null;
}
export interface DataRequestTable extends Base, Principal {
  type: string; status: string; actor: string; identity_method: string; details: string | null; due_at: string;
  rejected_reason: string | null; rejected_note: string | null; response: string | null; progress: string | null;
  overdue_notified_at: string | null; completed_at: string | null;
  /** Who started, completed or rejected it last (staff reference you pass); null when not given. */
  handled_by: string | null;
}
export interface HoldTable extends Base, Principal {
  kind: string; law_ref: string | null; scope: string | null; until: string | null;
  /** The one resource a Rule 8(3) log hold keeps (one row per resource); null for other holds. */
  resource?: string | null;
  /** SHA-256 of resource, for the unique key (short enough for MySQL indexes). */
  resource_hash?: string | null;
}
export interface ProcessingLogTable extends Base, Principal {
  actor: string | null; action: string; purpose_key: string | null; resource: string | null; fields: string | null; at: string;
}
export interface SharingLogTable extends Base, Principal {
  recipient_id: string; recipient_kind: string; data_items: string; purpose_key: string | null; at: string;
}
export interface BreachTable extends Base {
  aware_at: string; occurred_at: string | null; kind: string; description: string; location: string | null;
  likely_impact: string | null; data_items: string | null; affected_count: number | null; initial_notice_at: string | null;
  report_due_at: string; extension_until: string | null; reported_at: string | null; cause: string | null;
  mitigation: string | null; remediation: string | null; findings: string | null; status: string;
  due_soon_notified_at: string | null; overdue_notified_at: string | null;
}
export interface BreachNotificationTable extends Base, Principal {
  breach_id: string; channel: string; content: string; sent_at: string;
}
export interface NoticeDeliveryTable extends Base, Principal {
  notice_id: string; channel: string; sent_at: string; acknowledged_at: string | null;
}
export interface ErasureTable extends Base, Principal {
  source: string; resource: string; resource_hash: string; request_id: string | null; erased_at: string;
  /** The erasure (principal_states.erasure_generation) that erased it. */
  generation?: number;
}
export interface MarkerTable extends Base {
  key: string; at: string;
}

/** The outbox for s.6(6) / s.8(7)(b) processor duties (PN-1 … PN-4). */
export interface ProcessorNotificationTable extends Base, Principal {
  processor: string; event: string; channel: string;
  /** JSON, encrypted when an encryptionKey is set. */
  payload: string;
  status: string; attempts: number; last_error: string | null; delivered_at: string | null;
  /** Not sent before this time (backoff). */
  next_attempt_at: string | null;
  /** Lease of the server sending it; a send not finished by then can be claimed again. */
  claimed_until: string | null;
}

/** One row (id 'sahmati'): the last migrate() step applied. */
export interface SchemaVersionTable {
  id: string; version: number; updated_at: string;
}

export interface SahmatiDatabase {
  purposes: PurposeTable;
  notices: NoticeTable;
  consents: ConsentTable;
  principal_states: PrincipalStateTable;
  guardians: GuardianTable;
  nominees: NomineeTable;
  data_requests: DataRequestTable;
  holds: HoldTable;
  processing_logs: ProcessingLogTable;
  sharing_logs: SharingLogTable;
  breaches: BreachTable;
  breach_notifications: BreachNotificationTable;
  notice_deliveries: NoticeDeliveryTable;
  markers: MarkerTable;
  erasures: ErasureTable;
  processor_notifications: ProcessorNotificationTable;
  schema_version: SchemaVersionTable;
}
