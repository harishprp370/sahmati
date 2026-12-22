import { SahmatiElement } from './base.js';
import type { BannerState } from './client.js';
import { h } from './dom.js';

/**
 * <sahmati-banner api="/api/privacy"></sahmati-banner>
 *
 * Shows once, until the person decides; works for guests (visitor cookie) and signed-in people.
 * Accept and Reject have equal weight; nothing is pre-ticked.
 *
 * Attributes: api, position="bottom" (fixed, default) | "inline", always (show even after deciding).
 * Methods: open() shows it again (e.g. from a "Privacy choices" footer link).
 * Events: sahmati:change (detail: BannerState), sahmati:error.
 */
export class SahmatiBanner extends SahmatiElement {
  static override get observedAttributes(): string[] {
    return ['api', 'position', 'always'];
  }

  /** Latest state from the API. */
  state: BannerState | null = null;
  private customising = false;
  private picks = new Set<string>();
  private forced = false;
  private busy = false;
  private openNotice: string | null = null;
  private noticeText = new Map<string, string>();
  private error: string | null = null;

  override attributeChangedCallback(name: string, old: string | null, value: string | null): void {
    super.attributeChangedCallback(name, old, value);
    if (name !== 'api' && this.state) this.render();
  }

  /**
   * Whether the banner is showing. It never sets attributes on its own element (that would break
   * server-rendered React/Next pages at hydration); it shows or hides its shadow content instead.
   */
  get visible(): boolean {
    return !this.body.hidden;
  }

  async refresh(): Promise<void> {
    this.body.hidden = true;
    try {
      this.state = await this.client.banner();
      this.error = null;
    } catch (e) {
      this.fail(e);
      this.state = null;
    }
    this.render();
  }

  /** Show the banner again so the person can change their choices. */
  open(): void {
    this.forced = true;
    if (this.state) this.customise();
    else void this.refresh().then(() => this.customise());
  }

  protected override styles(): string {
    return `
      :host { display: contents; }
      :host([position=inline]) { display: block; }
      [part~=container][hidden] { display: none; }
      :host([position=bottom]) [part~=container], :host(:not([position])) [part~=container] {
        position: fixed; left: 0; right: 0; bottom: 0; z-index: var(--sahmati-z, 2147483000);
        padding: var(--sahmati-banner-gap, 12px);
      }
      .banner { max-width: var(--sahmati-banner-width, 760px); margin: 0 auto; box-shadow: 0 8px 30px rgb(0 0 0 / .18); }
      .choice-list { margin: .5em 0 0; }
      .equal { display: grid; grid-template-columns: repeat(auto-fit, minmax(9em, 1fr)); gap: .5em; margin-top: .75em; }
    `;
  }

  protected render(): void {
    const s = this.state;
    const show = Boolean(s && s.purposes.length && (!s.decided || this.forced || this.hasAttribute('always')));
    this.body.hidden = !show;
    if (!s || !show) {
      this.body.replaceChildren();
      return;
    }
    const titleId = 'banner-title';

    const purposes = h('ul', { class: 'list choice-list' }, s.purposes.map((p) => {
      const id = `pick-${p.purpose}`;
      const noticeOpen = this.openNotice === p.purpose;
      return h('li', {},
        this.customising
          ? h('label', { class: 'check', for: id },
            h('input', { type: 'checkbox', id, name: 'purpose', value: p.purpose, checked: this.picks.has(p.purpose), part: 'checkbox',
              onchange: (e: Event) => { if ((e.target as HTMLInputElement).checked) this.picks.add(p.purpose); else this.picks.delete(p.purpose); } }),
            h('span', {}, h('strong', {}, p.name), p.description ? h('span', { class: 'muted' }, ' — ', p.description) : null))
          : h('div', {}, h('strong', {}, p.name), p.description ? h('span', { class: 'muted' }, ' — ', p.description) : null),
        p.data_items.length ? h('div', { class: 'muted' }, `${this.t('dataUsed')}: ${p.data_items.join(', ')}`) : null,
        h('button', { type: 'button', class: 'link', id: `notice-${p.purpose}`, 'aria-expanded': String(noticeOpen), onclick: () => void this.toggleNotice(p.purpose) },
          noticeOpen ? this.t('hideNotice') : this.t('readNotice')),
        noticeOpen ? h('div', { class: 'notice', part: 'notice', tabindex: '0' }, this.noticeText.get(p.purpose) ?? this.t('loading')) : null,
      );
    }));

    const button = (label: string, onclick: () => void, extra = '') =>
      h('button', { type: 'button', id: extra, part: `button ${extra}`.trim(), disabled: this.busy, onclick }, label);

    // Accept and Reject: same component, same style, same size (no dark patterns).
    const actions = this.customising
      ? h('div', { class: 'equal' },
        button(this.t('rejectAll'), () => void this.save('reject'), 'reject'),
        button(this.t('saveChoices'), () => void this.save('custom'), 'save'),
        button(this.t('acceptAll'), () => void this.save('accept'), 'accept'))
      : h('div', { class: 'equal' },
        button(this.t('rejectAll'), () => void this.save('reject'), 'reject'),
        button(this.t('acceptAll'), () => void this.save('accept'), 'accept'),
        h('button', { type: 'button', id: 'choose', class: 'secondary', part: 'button choose', disabled: this.busy, onclick: () => this.customise() }, this.t('choose')));

    this.swap(h('section', { class: 'card banner', part: 'banner card', role: 'region', 'aria-labelledby': titleId },
      h('h2', { id: titleId }, this.t('bannerTitle')),
      h('p', {}, this.t('bannerIntro')),
      purposes,
      this.error ? h('p', { class: 'error', role: 'alert' }, this.error) : null,
      actions,
      h('p', { class: 'muted', style: 'margin:.75em 0 0' }, this.t('changeLater')),
    ));
  }

  private customise(): void {
    this.customising = true;
    this.picks = new Set((this.state?.purposes ?? []).filter((p) => p.state === 'granted').map((p) => p.purpose));
    this.render();
  }

  private async toggleNotice(purpose: string): Promise<void> {
    this.openNotice = this.openNotice === purpose ? null : purpose;
    this.render();
    if (this.openNotice && !this.noticeText.has(purpose)) {
      try {
        this.noticeText.set(purpose, (await this.client.notice(purpose)).body);
      } catch (e) {
        this.noticeText.set(purpose, this.fail(e));
      }
      this.render();
    }
  }

  private async save(choice: 'accept' | 'reject' | 'custom'): Promise<void> {
    const chosen = choice === 'custom' ? [...this.picks] : [];
    this.busy = true;
    this.render();
    try {
      const shown = Object.fromEntries((this.state?.purposes ?? []).filter((p) => p.notice_id).map((p) => [p.purpose, p.notice_id as string]));
      this.state = await this.client.saveBanner(choice, chosen, shown);
      this.error = null;
      this.forced = false;
      this.customising = false;
      this.announce(this.t('saved'));
      this.emit('sahmati:change', this.state);
    } catch (e) {
      this.error = this.fail(e);
    } finally {
      this.busy = false;
      this.render();
    }
  }
}
