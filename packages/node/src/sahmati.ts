import { Kysely } from 'kysely';
import { assertValidConfig, type DeepPartial, resolveConfig, type SahmatiConfig, validateConfig } from './config.js';
import type { Context } from './context.js';
import { Breaches } from './breaches.js';
import { Consents } from './consents.js';
import { Cipher, type EncryptionKey } from './crypto.js';
import { migrate } from './db/migrate.js';
import { TablePrefixPlugin } from './db/prefix.js';
import type { SahmatiDatabase } from './db/schema.js';
import { type EventName, Events, type Listener } from './events.js';
import { Holds } from './holds.js';
import { type LogAction, type LogOptions, Logs } from './logs.js';
import { Notices } from './notices.js';
import { PersonalData } from './personal-data.js';
import { Principals } from './principals.js';
import { type Identify, type Notifier, Processors } from './processors.js';
import { Purposes } from './purposes.js';
import { Requests } from './requests.js';
import { Retention } from './retention.js';
import { type Clock, type PrincipalLike, systemClock } from './support.js';

export interface SahmatiOptions {
  /**
   * Your Kysely instance (Postgres, MySQL or SQLite). Sahmati uses its connection but not
   * its plugins (CamelCasePlugin and the like), and adds its own table prefix.
   */
  db: Kysely<any>;
  config: DeepPartial<SahmatiConfig>;
  /**
   * Secret used to encrypt access-request exports at rest (AES-256-GCM).
   * Strongly recommended in production; without it exports are stored as plain JSON. Use 32
   * random bytes (`openssl rand -base64 32`); the AES key is derived from it with HKDF-SHA256.
   */
  encryptionKey?: EncryptionKey;
  /**
   * Keys used before `encryptionKey`, still accepted for reading. After a key change, keep the
   * old key here and run `requests.reencrypt()`; remove it once that reports nothing unreadable.
   */
  previousEncryptionKeys?: EncryptionKey[];
  /** Functions named by `processors.<key>.notify.handler` (PN-1). Throw to have the send retried. */
  notifiers?: Record<string, Notifier>;
  /**
   * What processors need to find the person in their own system, e.g. `{ email }`. Called before
   * erasure, while the data still exists; stored with the notification (encrypted when an
   * encryptionKey is set) and removed once delivered (PN-3).
   */
  identify?: Identify;
  /** For tests and jobs: control "now". */
  clock?: Clock;
  /** Skip config validation at start-up (not recommended). */
  skipValidation?: boolean;
}

/**
 * DPDP Act building blocks, embedded in your app.
 *
 *   const sahmati = createSahmati({ db, config, encryptionKey: process.env.SAHMATI_KEY });
 *   await sahmati.migrate();
 *   if (await sahmati.consents.has(user, 'marketing')) { ... }
 */
export class Sahmati {
  readonly config: SahmatiConfig;
  readonly events: Events;
  readonly purposes: Purposes;
  readonly notices: Notices;
  readonly principals: Principals;
  readonly holds: Holds;
  readonly logs: Logs;
  readonly consents: Consents;
  readonly personalData: PersonalData;
  readonly requests: Requests;
  readonly breaches: Breaches;
  readonly retention: Retention;
  /** Processor notifications: the outbox for withdrawals and erasures (PN-1 … PN-4). */
  readonly processors: Processors;
  private readonly ctx: Context;

  constructor(options: SahmatiOptions) {
    this.config = resolveConfig(options.config);
    if (!options.skipValidation) assertValidConfig(this.config);
    this.events = new Events();
    // Sahmati's own Kysely on the caller's connection, without the caller's plugins: a
    // CamelCasePlugin (or any plugin that renames columns) would hide the columns Sahmati reads.
    const db = options.db.withoutPlugins().withPlugin(new TablePrefixPlugin(this.config.table_prefix)) as Kysely<SahmatiDatabase>;
    this.ctx = { db, config: this.config, clock: options.clock ?? systemClock, events: this.events };

    this.purposes = new Purposes(this.ctx);
    this.notices = new Notices(this.ctx, this.purposes);
    this.principals = new Principals(this.ctx);
    this.holds = new Holds(this.ctx);
    this.logs = new Logs(this.ctx, this.holds);
    const cipher = options.encryptionKey ? new Cipher(options.encryptionKey, options.previousEncryptionKeys ?? []) : null;
    this.processors = new Processors(this.ctx, cipher, options.notifiers ?? {}, options.identify ?? null);
    this.consents = new Consents(this.ctx, this.purposes, this.notices, this.principals, this.holds, this.processors);
    this.personalData = new PersonalData(this.ctx, this.holds);
    this.requests = new Requests(this.ctx, this.principals, this.personalData, this.holds, this.logs, this.consents, this.purposes,
      cipher, this.processors);
    this.breaches = new Breaches(this.ctx);
    this.retention = new Retention(this.ctx, this.principals, this.personalData, this.holds, this.purposes, this.processors, this.requests);
  }

  /** Create Sahmati's tables (idempotent) and sync purposes from config. */
  async migrate(): Promise<void> {
    await migrate(this.ctx.db, this.config.table_prefix);
    await this.purposes.sync();
  }

  /** Listen to an event (or '*' for all). Returns an unsubscribe function. */
  on<E extends EventName | '*'>(event: E, listener: Listener<E>): () => void {
    return this.events.on(event, listener);
  }

  /** Shortcut for `consents.has`. */
  has(principal: PrincipalLike, purpose: string): Promise<boolean> {
    return this.consents.has(principal, purpose);
  }

  /** Shortcut for `logs.log`. */
  log(principal: PrincipalLike, action: LogAction, options?: LogOptions | string | null, resource: string | null = null) {
    return options !== null && typeof options === 'object'
      ? this.logs.log(principal, action, options)
      : this.logs.log(principal, action, { purpose: options ?? null, resource });
  }

  /** Run every few minutes: request.overdue, breach reminders, and processor notifications that are due. */
  async checkDeadlines(): Promise<{ requests: number; breaches: number; processors: { delivered: number; retrying: number; failed: number } }> {
    return {
      requests: await this.requests.checkDeadlines(),
      breaches: await this.breaches.checkDeadlines(),
      processors: await this.processors.deliverPending(),
    };
  }

  /** Problems with the config; empty when valid. */
  validateConfig(): string[] {
    return validateConfig(this.config);
  }
}

export function createSahmati(options: SahmatiOptions): Sahmati {
  return new Sahmati(options);
}
