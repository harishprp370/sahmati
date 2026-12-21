import { SahmatiElement } from './base.js';
import type { SahmatiClient } from './client.js';
import { SahmatiConsents } from './consents.js';
import { h } from './dom.js';
import type { Labels } from './labels.js';
import { SahmatiRequests } from './requests.js';

/**
 * <sahmati-privacy-centre api="/api/privacy"></sahmati-privacy-centre>
 *
 * A whole privacy page: consent settings, rights requests and the contact line, from one API call.
 */
export class SahmatiPrivacyCentre extends SahmatiElement {
  private consents: SahmatiConsents;
  private requests: SahmatiRequests;
  private contact: HTMLElement;
  private loadError: string | null = null;

  constructor() {
    super();
    this.consents = document.createElement('sahmati-consents') as SahmatiConsents;
    this.requests = document.createElement('sahmati-requests') as SahmatiRequests;
    this.consents.setAttribute('managed', '');
    this.requests.setAttribute('managed', '');
    this.contact = h('p', { class: 'muted', part: 'contact' });
    // Child events bubble up; after a consent change the request list stays current and vice versa.
    this.addEventListener('sahmati:change', (e) => {
      const d = (e as CustomEvent).detail;
      if (e.target === this.consents && d?.consents) this.requests.setOverview(d);
      if (e.target === this.requests && d?.overview) this.consents.setOverview(d.overview);
    });
  }

  override set client(c: SahmatiClient) {
    super.client = c;
  }
  override get client(): SahmatiClient {
    return super.client;
  }
  override set labels(l: Partial<Labels>) {
    super.labels = l;
    this.consents.labels = l;
    this.requests.labels = l;
  }
  override get labels(): Labels {
    return super.labels;
  }

  async refresh(): Promise<void> {
    this.consents.client = this.client;
    this.requests.client = this.client;
    this.loading();
    try {
      const o = await this.client.overview();
      this.loadError = null;
      this.render();
      this.consents.setOverview(o);
      this.requests.setOverview(o);
      this.contact.textContent = o.contact ? `${this.t('contact')}: ${o.contact}` : '';
    } catch (e) {
      this.loadError = this.fail(e);
      this.render();
    }
  }

  protected override styles(): string {
    return '.centre > * + * { margin-top: 1em; }';
  }

  protected render(): void {
    if (this.loadError) return this.loadFailed(this.loadError);
    this.swap(h('div', { class: 'centre' }, this.consents, this.requests, this.contact));
  }
}
