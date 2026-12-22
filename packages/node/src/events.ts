import { EventEmitter } from 'node:events';
import { isoOut, type PrincipalRef } from './support.js';

/** Every event payload (spec/events.md). */
export interface SahmatiEvent {
  event: EventName;
  at: string;
  principal?: PrincipalRef;
  [key: string]: unknown;
}

export type EventName =
  | 'consent.granted'
  | 'consent.denied'
  | 'consent.withdrawn'
  | 'notice.published'
  | 'notice.delivered'
  | 'request.opened'
  | 'request.completed'
  | 'request.rejected'
  | 'request.overdue'
  | 'principal.restricted'
  | 'principal.erased'
  | 'principal.inactivity_notice'
  | 'breach.recorded'
  | 'breach.report_due_soon'
  | 'breach.report_overdue'
  | 'data.shared'
  | 'retention.due'
  | 'processor.notification_failed';

type P = PrincipalRef;
/** The fields each event carries besides `event` and `at` (spec/events.md). */
export interface EventPayloads {
  'consent.granted': { principal: P; purpose: string; notice_id: string | null; actor: string; record_id: string };
  'consent.denied': { principal: P; purpose: string; notice_id: string | null; record_id: string };
  'consent.withdrawn': { principal: P; purpose: string; processors: string[]; record_id: string };
  'notice.published': { notice_id: string; version: number; purpose_keys: string[] };
  'notice.delivered': { principal: P; notice_id: string; channel: string; delivery_id: string };
  'request.opened': { principal: P; request_id: string; type: string; due_at: string | null };
  'request.completed': { principal: P; request_id: string; type: string; holds: unknown[] };
  'request.rejected': { principal: P; request_id: string; reason: string };
  'request.overdue': { principal: P; request_id: string; due_at: string };
  'principal.restricted': { principal: P; request_id: string };
  'principal.erased': { principal: P; items: string[]; processors: string[] };
  'principal.inactivity_notice': { principal: P; erase_at: string };
  'breach.recorded': { breach_id: string; report_due_at: string | null };
  'breach.report_due_soon': { breach_id: string; report_due_at: string | null };
  'breach.report_overdue': { breach_id: string };
  'data.shared': { principal: P; recipient_id: string; data_items: string[] };
  'retention.due': { principal: P; purpose: string; consent_id: string };
  'processor.notification_failed': { principal: P; notification_id: string; processor: string; source_event: string; attempts: number; error: string };
}

/** The payload of one event, typed: `on('consent.withdrawn', (e) => e.processors)`. */
export type EventOf<E extends EventName | '*'> = E extends EventName ? SahmatiEvent & { event: E } & EventPayloads[E] : SahmatiEvent;

export type Listener<E extends EventName | '*' = '*'> = (event: EventOf<E>) => void | Promise<void>;

/**
 * In-process events. Listeners run after the change is saved; a listener that throws
 * or rejects never breaks the caller (errors go to the 'error' listener, if any).
 */
export class Events {
  private emitter = new EventEmitter();

  on<E extends EventName | '*'>(name: E, listener: Listener<E>): () => void {
    this.emitter.on(name, listener);
    return () => this.emitter.off(name, listener);
  }

  /** Errors from listeners, and from background jobs (then `event` is null). */
  onError(listener: (error: unknown, event: SahmatiEvent | null) => void): void {
    this.emitter.on('listener-error', listener);
  }

  emit(event: SahmatiEvent): void {
    event.at = isoOut(event.at) ?? event.at;   // to the second, like every date Sahmati shows (2.26)
    for (const name of [event.event, '*']) {
      for (const listener of this.emitter.listeners(name) as Listener[]) {
        try {
          const result = listener(event);
          if (result && typeof (result as Promise<void>).catch === 'function') {
            (result as Promise<void>).catch((e) => this.fail(e, event));
          }
        } catch (e) {
          this.fail(e, event);
        }
      }
    }
  }

  /** Report an error a job caught and carried on past (e.g. one failing erase source). */
  reportError(error: unknown): void {
    this.fail(error, null);
  }

  private fail(error: unknown, event: SahmatiEvent | null): void {
    if (this.emitter.listenerCount('listener-error') > 0) {
      this.emitter.emit('listener-error', error, event);
    } else {
      console.error(event ? `[sahmati] listener for ${event.event} failed:` : '[sahmati] job error:', error);
    }
  }
}
