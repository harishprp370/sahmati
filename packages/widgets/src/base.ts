import { SahmatiApiError, SahmatiClient } from './client.js';
import { h } from './dom.js';
import { defaultLabels, type LabelKey, type Labels } from './labels.js';
import { baseStyles } from './styles.js';

const HTMLElementBase: typeof HTMLElement = typeof HTMLElement === 'undefined' ? (class {} as typeof HTMLElement) : HTMLElement;

/**
 * Shared behaviour: shadow DOM, the API client (from the `api` attribute or the `client` property),
 * labels, a live region for messages, and `sahmati:change` / `sahmati:error` events.
 */
export abstract class SahmatiElement extends HTMLElementBase {
  static get observedAttributes(): string[] {
    return ['api'];
  }

  protected root: ShadowRoot;
  protected live: HTMLElement;
  protected body: HTMLElement;
  private _client: SahmatiClient | null = null;
  private _labels: Partial<Labels> = {};
  private connected = false;

  constructor() {
    super();
    this.root = this.attachShadow({ mode: 'open' });
    const style = document.createElement('style');
    style.textContent = baseStyles + this.styles();
    this.body = h('div', { part: 'container' });
    this.live = h('div', { class: 'sr', 'aria-live': 'polite', role: 'status' });
    this.root.append(style, this.body, this.live);
  }

  /** API client. Defaults to one built from the `api` attribute (default "/api/privacy"). */
  get client(): SahmatiClient {
    return (this._client ??= new SahmatiClient({ base: this.getAttribute('api') ?? undefined, credentials: (this.getAttribute('credentials') as RequestCredentials) ?? undefined }));
  }
  set client(c: SahmatiClient) {
    this._client = c;
    if (this.connected) void this.refresh();
  }

  /** Override any text. */
  get labels(): Labels {
    return { ...defaultLabels, ...this._labels };
  }
  set labels(l: Partial<Labels>) {
    this._labels = l;
    if (this.connected) this.render();
  }

  connectedCallback(): void {
    this.connected = true;
    if (!this.hasAttribute('managed')) void this.refresh();
  }

  disconnectedCallback(): void {
    this.connected = false;
  }

  attributeChangedCallback(name: string, old: string | null, value: string | null): void {
    if (name === 'api' && old !== value) {
      this._client = null;
      if (this.connected) void this.refresh();
    }
  }

  /** Reload from the API and redraw. */
  abstract refresh(): Promise<void>;
  protected abstract render(): void;
  protected styles(): string {
    return '';
  }

  protected t(key: LabelKey | string): string {
    return (this.labels as Record<string, string>)[key] ?? key;
  }

  protected announce(message: string): void {
    this.live.textContent = '';
    // Re-set on the next frame so screen readers announce repeated messages.
    setTimeout(() => (this.live.textContent = message), 30);
  }

  protected emit(name: 'sahmati:change' | 'sahmati:error', detail: unknown): void {
    this.dispatchEvent(new CustomEvent(name, { detail, bubbles: true, composed: true }));
  }

  protected fail(error: unknown): string {
    const message = error instanceof SahmatiApiError || error instanceof Error ? error.message : String(error);
    this.emit('sahmati:error', { error, message });
    this.announce(message);
    return message;
  }

  /** Replace the content, keeping keyboard focus on the element with the same id. */
  protected swap(...nodes: Node[]): void {
    const focused = (this.root.activeElement as HTMLElement | null)?.id;
    if (focused) this.focusId = focused;
    this.body.replaceChildren(...nodes);
    if (!this.focusId) return;
    // Restore only if focus is still ours to give back (it fell to the page body, or stayed on this widget).
    const active = document.activeElement;
    if (!focused && active && active !== document.body && active !== this) {
      this.focusId = null;
      return;
    }
    const el = this.root.getElementById(this.focusId) as (HTMLElement & { disabled?: boolean }) | null;
    if (el && !el.disabled) {
      el.focus();
      this.focusId = null;
    }
    // A disabled element (e.g. while saving) can't take focus: try again on the next redraw.
  }

  private focusId: string | null = null;

  protected loading(): void {
    this.body.replaceChildren(h('p', { class: 'muted' }, this.t('loading')));
  }

  protected loadFailed(message: string): void {
    this.swap(h('div', { class: 'card', part: 'card' },
      h('p', { class: 'error', role: 'alert' }, message),
      h('button', { class: 'secondary', part: 'button', type: 'button', id: 'retry', onclick: () => void this.refresh() }, this.t('retry'))));
  }
}
