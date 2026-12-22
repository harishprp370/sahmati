import { SahmatiElement } from './base.js';
import type { Overview } from './client.js';
import { h } from './dom.js';

/**
 * <sahmati-consents api="/api/privacy"></sahmati-consents>
 *
 * The signed-in person's consent settings: one switch per purpose. Turning one off withdraws
 * consent at once (s.6(4): as easy as giving it).
 * Events: sahmati:change (detail: Overview), sahmati:error.
 */
export class SahmatiConsents extends SahmatiElement {
  overview: Overview | null = null;
  private busy = new Set<string>();
  private openNotice: string | null = null;
  private noticeText = new Map<string, string>();
  private loadError: string | null = null;

  async refresh(): Promise<void> {
    if (!this.overview) this.loading();
    try {
      this.setOverview(await this.client.overview());
    } catch (e) {
      this.loadError = this.fail(e);
      this.render();
    }
  }

  /** Used by <sahmati-privacy-centre> to share one API call. */
  setOverview(o: Overview): void {
    this.overview = o;
    this.loadError = null;
    this.render();
  }

  protected render(): void {
    if (this.loadError && !this.overview) return this.loadFailed(this.loadError);
    const o = this.overview;
    if (!o) return;
    const titleId = 'consents-title';
    const stateText: Record<string, string> = {
      granted: this.t('stateGranted'), denied: this.t('stateDenied'), withdrawn: this.t('stateWithdrawn'), none: this.t('stateNone'),
    };

    this.swap(h('section', { class: 'card', part: 'card', 'aria-labelledby': titleId },
      h('h2', { id: titleId }, this.t('consentsTitle')),
      o.restricted ? h('p', { class: 'muted', role: 'note' }, this.t('restricted')) : null,
      o.consents.length === 0 ? h('p', { class: 'muted' }, this.t('noPurposes')) : null,
      h('ul', { class: 'list' }, o.consents.map((c) => {
        const id = `switch-${c.purpose}`;
        const descId = `${id}-desc`;
        const noticeOpen = this.openNotice === c.purpose;
        return h('li', { part: 'purpose' },
          h('div', { class: 'row' },
            h('div', {},
              h('label', { for: id, style: 'margin:0' }, c.name),
              h('div', { id: descId, class: 'muted' },
                c.description ? h('div', {}, c.description) : null,
                c.data_items.length ? h('div', {}, `${this.t('dataUsed')}: ${c.data_items.join(', ')}`) : null,
                c.child_blocked ? h('div', {}, this.t('childBlocked')) : h('div', {}, stateText[c.state] ?? c.state)),
            ),
            h('input', {
              type: 'checkbox', role: 'switch', class: 'switch', part: 'switch', id, 'aria-describedby': descId,
              checked: c.state === 'granted', disabled: c.child_blocked || this.busy.has(c.purpose),
              onchange: (e: Event) => void this.toggle(c.purpose, (e.target as HTMLInputElement).checked),
            }),
          ),
          h('button', { type: 'button', class: 'link', id: `notice-${c.purpose}`, 'aria-expanded': String(noticeOpen), onclick: () => void this.toggleNotice(c.purpose) },
            noticeOpen ? this.t('hideNotice') : this.t('readNotice')),
          noticeOpen ? h('div', { class: 'notice', part: 'notice', tabindex: '0' }, this.noticeText.get(c.purpose) ?? this.t('loading')) : null,
        );
      })),
    ));
  }

  private async toggle(purpose: string, on: boolean): Promise<void> {
    this.busy.add(purpose);
    this.render();
    try {
      const shown = this.overview?.consents.find((c) => c.purpose === purpose)?.notice_id ?? null;
      this.overview = await this.client.setConsent(purpose, on ? 'grant' : 'withdraw', on ? shown : null);
      this.announce(this.t('saved'));
      this.emit('sahmati:change', this.overview);
    } catch (e) {
      this.fail(e);
    } finally {
      this.busy.delete(purpose);
      this.render(); // redraws from server state, so a failed toggle snaps back
    }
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
}
