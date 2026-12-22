import { type Context, type Db, insertOnce, isDuplicate, stamps } from './context.js';
import { noticeScopeHash } from './db/migrate.js';
import { ErrorCode, SahmatiError } from './errors.js';
import type { Purposes } from './purposes.js';
import { type Notice, type NoticeDelivery, notice as toNotice, noticeDelivery } from './records.js';
import { iso, json, type PrincipalLike, type PrincipalRef, principalColumns, principalRef } from './support.js';

export interface NoticeOverrides {
  body?: string;
  locale?: string;
  withdraw_url?: string;
  rights_url?: string;
  complaint_info?: string;
  contact?: string;
}

/** Versioned, immutable notices (s.5, Rule 3; N-1 … N-3). */
export class Notices {
  constructor(private ctx: Context, private purposes: Purposes) {}

  async publish(purposeKeys: string[], overrides: NoticeOverrides = {}): Promise<Notice> {
    const keys = [...new Set(purposeKeys)].sort();
    const defs = keys.map((k) => this.purposes.get(k));
    const dataItems = [...new Set(defs.flatMap((p) => p.data_items ?? []))];
    const locale = overrides.locale ?? this.ctx.config.locale;
    const fields = {
      withdraw_url: overrides.withdraw_url ?? this.ctx.config.urls.withdraw,
      rights_url: overrides.rights_url ?? this.ctx.config.urls.rights,
      complaint_info: overrides.complaint_info ?? this.ctx.config.complaint_info,
      contact: overrides.contact ?? this.ctx.config.contact,
    };

    const missing = Object.entries(fields).filter(([, v]) => !v).map(([k]) => k);
    for (const p of defs) if (!p.description) missing.push(`purposes.${p.key}.description`);
    if (dataItems.length === 0) missing.push('data_items');
    if (missing.length) {
      throw new SahmatiError(ErrorCode.NOTICE_INCOMPLETE, `Notice is missing required fields (Rule 3): ${missing.join(', ')}`);
    }

    const keysJson = json(keys)!;
    const scopeHash = noticeScopeHash(locale, keys);
    // (scope_hash, version) is unique: if another publish takes the version first, take the next.
    let notice: Notice | null = null;
    for (let attempt = 0; notice === null; attempt++) {
      const last = await this.ctx.db.selectFrom('notices').select((eb) => eb.fn.max('version').as('v'))
        .where('scope_hash', '=', scopeHash).executeTakeFirst();
      const row = {
        ...stamps(this.ctx), ...fields, locale, purpose_keys: keysJson, data_items: json(dataItems)!,
        version: Number(last?.v ?? 0) + 1, scope_hash: scopeHash,
        body: overrides.body ?? defaultBody(defs, dataItems, fields),
        published_at: iso(this.ctx.clock.now()),
      };
      try {
        await this.ctx.db.insertInto('notices').values(row).execute();
        notice = toNotice(row);
      } catch (error) {
        if (!isDuplicate(error) || attempt >= 4) throw error;
      }
    }

    this.ctx.events.emit({ event: 'notice.published', at: iso(this.ctx.clock.now()), notice_id: notice.id, version: notice.version, purpose_keys: notice.purpose_keys });
    return notice;
  }

  /** Latest published notice covering the purpose, in the locale or falling back to English (N-3). */
  async current(purposeKey: string, locale?: string, db: Db = this.ctx.db): Promise<Notice | null> {
    for (const loc of [...new Set([locale ?? this.ctx.config.locale, 'en'])]) {
      const rows = await db.selectFrom('notices').selectAll()
        .where('locale', '=', loc).where('published_at', 'is not', null)
        .where('purpose_keys', 'like', `%${JSON.stringify(purposeKey)}%`)
        .orderBy('published_at', 'desc').orderBy('id', 'desc').limit(1).execute();   // the quoted key matches only that element
      const hit = rows.map(toNotice).find((n) => n.purpose_keys.includes(purposeKey));
      if (hit) return hit;
    }
    return null;
  }

  async find(id: string, db: Db = this.ctx.db): Promise<Notice | null> {
    const row = await db.selectFrom('notices').selectAll().where('id', '=', id).where('published_at', 'is not', null).executeTakeFirst();
    return row ? toNotice(row) : null;
  }

  /**
   * Re-notice campaign (s.5(2), RN-1). Each person gets the notice once; `send` does the sending.
   * The delivery is claimed first, so parallel runs can't send twice; a failed send is released for retry.
   */
  async deliver(notice: Notice, principals: Iterable<PrincipalLike> | AsyncIterable<PrincipalLike>, channel = 'email',
    send?: (ref: PrincipalRef, notice: Notice) => unknown | Promise<unknown>): Promise<number> {
    let count = 0;
    for await (const p of principals as AsyncIterable<PrincipalLike>) {
      const ref = principalRef(p);
      const row = { ...stamps(this.ctx), ...principalColumns(ref), notice_id: notice.id, channel, sent_at: iso(this.ctx.clock.now()), acknowledged_at: null };
      if (!(await insertOnce(this.ctx.db, 'notice_deliveries', row))) continue;
      if (send) {
        try {
          await send(ref, notice);
        } catch (e) {
          await this.ctx.db.deleteFrom('notice_deliveries').where('id', '=', row.id).execute();
          throw e;
        }
      }
      const delivery: NoticeDelivery = noticeDelivery(row);
      this.ctx.events.emit({ event: 'notice.delivered', at: row.sent_at, principal: ref, notice_id: notice.id, channel, delivery_id: delivery.id });
      count++;
    }
    return count;
  }

  async acknowledge(notice: Notice, principal: PrincipalLike): Promise<void> {
    await this.ctx.db.updateTable('notice_deliveries').set({ acknowledged_at: iso(this.ctx.clock.now()) })
      .where('notice_id', '=', notice.id).where('acknowledged_at', 'is', null)
      .where('principal_type', '=', principalRef(principal).type).where('principal_id', '=', principalRef(principal).id).execute();
  }
}

function defaultBody(defs: { name: string; description: string }[], dataItems: string[], f: Record<string, string>): string {
  return [
    '## How we use your personal data', '',
    ...defs.flatMap((p) => [`**${p.name}**: ${p.description}`, '']),
    `Data we use: ${dataItems.join(', ')}.`, '',
    `Withdraw your consent any time: ${f.withdraw_url}`,
    `Use your rights (access, correction, erasure, grievance, nomination): ${f.rights_url}`,
    f.complaint_info,
    `Questions: ${f.contact}`,
  ].join('\n');
}
