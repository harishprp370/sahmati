import { EventEmitter } from 'node:events';
import type { PrincipalRef } from './support.js';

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
  | 'retention.due';

export type Listener = (event: SahmatiEvent) => void | Promise<void>;

/**
 * In-process events. Listeners run after the change is saved; a listener that throws
 * or rejects never breaks the caller (errors go to the 'error' listener, if any).
 */
export class Events {
  private emitter = new EventEmitter();

  on(name: EventName | '*', listener: Listener): () => void {
    this.emitter.on(name, listener);
    return () => this.emitter.off(name, listener);
  }

  onError(listener: (error: unknown, event: SahmatiEvent) => void): void {
    this.emitter.on('listener-error', listener);
  }

  emit(event: SahmatiEvent): void {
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

  private fail(error: unknown, event: SahmatiEvent): void {
    if (this.emitter.listenerCount('listener-error') > 0) {
      this.emitter.emit('listener-error', error, event);
    } else {
      console.error(`[sahmati] listener for ${event.event} failed:`, error);
    }
  }
}

/** Collects events during a unit of work and emits them only after it succeeds. */
export class EventBuffer {
  private pending: SahmatiEvent[] = [];
  add(event: SahmatiEvent): void {
    this.pending.push(event);
  }
  flush(events: Events): void {
    const list = this.pending;
    this.pending = [];
    list.forEach((e) => events.emit(e));
  }
}
