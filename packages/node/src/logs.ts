import { type Context, type Db, stamps } from './context.js';
import type { Holds } from './holds.js';
import { type ProcessingLog, processingLog, type SharingLog, sharingLog } from './records.js';
import { addDays, iso, json, type PrincipalLike, principalColumns, principalRef } from './support.js';

export const LOG_ACTIONS = ['read', 'create', 'update', 'delete', 'export', 'share'] as const;
export type LogAction = (typeof LOG_ACTIONS)[number];

export interface LogOptions {
  purpose?: string | null;
  /** What was processed ("orders/1"); kept for a year (Rule 8(3)). */
  resource?: string | null;
  fields?: string[] | null;
  /** Who did it (staff id, service name). */
  actor?: string | null;
  /** Run inside your transaction. */
  db?: Db;
}

/** Processing and sharing logs (Rule 6(1)(e), s.11(1)(b)). */
export class Logs {
  constructor(private ctx: Context, private holds: Holds) {}

  /**
   * Log processing; also keeps the resource for a year (Rule 8(3), H-1).
   * `log(p, 'read', { purpose, resource, fields, actor })`. The positional form
   * `log(p, action, purpose, resource, fields, actor, db)` still works.
   */
  async log(p: PrincipalLike, action: LogAction, options?: LogOptions | string | null, ...rest: unknown[]): Promise<ProcessingLog> {
    const o: LogOptions = options !== null && typeof options === 'object'
      ? options
      : { purpose: options ?? null, resource: rest[0] as string | null, fields: rest[1] as string[] | null, actor: rest[2] as string | null, db: rest[3] as Db | undefined };
    const purpose = o.purpose ?? null, resource = o.resource ?? null, fields = o.fields ?? null, actor = o.actor ?? null;
    const db = o.db ?? this.ctx.db;
    if (!LOG_ACTIONS.includes(action)) throw new TypeError(`Unknown log action '${action}'.`);
    const ref = principalRef(p);
    const at = this.ctx.clock.now();
    const row = { ...stamps(this.ctx), ...principalColumns(ref), actor, action, purpose_key: purpose, resource, fields: json(fields), at: iso(at) };
    await db.insertInto('processing_logs').values(row).execute();
    await this.holds.extendLogHold(ref, resource, addDays(at, this.ctx.config.retention.log_hold_days), db);
    return processingLog(row);
  }

  /** Data shared with a processor or another fiduciary (L-1). Shows up in access requests. */
  async share(p: PrincipalLike, recipientId: string, dataItems: string[], purpose: string | null = null,
    recipientKind: 'processor' | 'fiduciary' = 'processor'): Promise<SharingLog> {
    const ref = principalRef(p);
    const at = iso(this.ctx.clock.now());
    const row = { ...stamps(this.ctx), ...principalColumns(ref), recipient_id: recipientId, recipient_kind: recipientKind, data_items: json(dataItems)!, purpose_key: purpose, at };
    await this.ctx.db.insertInto('sharing_logs').values(row).execute();
    await this.log(ref, 'share', { purpose, fields: dataItems, actor: recipientId });
    this.ctx.events.emit({ event: 'data.shared', at, principal: ref, recipient_id: recipientId, data_items: dataItems });
    return sharingLog(row);
  }

  async sharingFor(p: PrincipalLike, db: Db = this.ctx.db): Promise<SharingLog[]> {
    const ref = principalRef(p);
    const rows = await db.selectFrom('sharing_logs').selectAll()
      .where('principal_type', '=', ref.type).where('principal_id', '=', ref.id).orderBy('id').execute();
    return rows.map(sharingLog);
  }
}
