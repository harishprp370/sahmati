import { SahmatiElement } from './base.js';
import type { Overview } from './client.js';
import { formatDate, h } from './dom.js';

/**
 * <sahmati-requests api="/api/privacy"></sahmati-requests>
 *
 * Lets the signed-in person use their rights (ss.11–14) and see their requests.
 * Events: sahmati:change (detail: { request, overview }), sahmati:error.
 */
export class SahmatiRequests extends SahmatiElement {
  overview: Overview | null = null;
  private type = '';
  private message = '';
  private nomineeName = '';
  private nomineeContact = '';
  private sending = false;
  private formError: string | null = null;
  private confirmation: string | null = null;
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

  setOverview(o: Overview): void {
    this.overview = o;
    this.loadError = null;
    if (!o.request_types.includes(this.type)) this.type = o.request_types[0] ?? '';
    this.render();
  }

  protected render(): void {
    if (this.loadError && !this.overview) return this.loadFailed(this.loadError);
    const o = this.overview;
    if (!o) return;
    const titleId = 'requests-title';
    const typeId = 'request-type';
    const msgId = 'request-message';
    const field = (id: string, label: string, value: string, set: (v: string) => void) => {
      return h('div', {}, h('label', { for: id }, label),
        h('input', { type: 'text', id, value, required: true, maxlength: 200, oninput: (e: Event) => set((e.target as HTMLInputElement).value) }));
    };

    const form = o.request_types.length ? h('form', { class: 'stack', part: 'form', onsubmit: (e: Event) => { e.preventDefault(); void this.submit(); } },
      h('div', {},
        h('label', { for: typeId }, this.t('requestType')),
        h('select', { id: typeId, onchange: (e: Event) => { this.type = (e.target as HTMLSelectElement).value; this.render(); } },
          o.request_types.map((t) => h('option', { value: t, selected: t === this.type }, this.t(`type.${t}`))))),
      this.type === 'nomination' ? field('nominee-name', this.t('nomineeName'), this.nomineeName, (v) => (this.nomineeName = v)) : null,
      this.type === 'nomination' ? field('nominee-contact', this.t('nomineeContact'), this.nomineeContact, (v) => (this.nomineeContact = v)) : null,
      h('div', {},
        h('label', { for: msgId }, this.t('message')),
        h('textarea', { id: msgId, maxlength: 2000, oninput: (e: Event) => (this.message = (e.target as HTMLTextAreaElement).value) }, this.message)),
      this.formError ? h('p', { class: 'error', role: 'alert' }, this.formError) : null,
      this.confirmation ? h('p', { role: 'status' }, this.confirmation) : null,
      h('div', { class: 'actions' }, h('button', { type: 'submit', id: 'submit', part: 'button submit', disabled: this.sending || !this.type }, this.t('submit'))),
    ) : null;

    const list = o.requests.length
      ? h('ul', { class: 'list' }, o.requests.map((r) => h('li', { part: 'request' },
        h('div', { class: 'row' },
          h('div', {},
            h('h3', {}, this.t(`type.${r.type}`)),
            h('div', { class: 'muted' }, formatDate(r.created_at),
              r.status === 'open' || r.status === 'in_progress' ? ` · ${this.t('due')} ${formatDate(r.due_at)}` : '')),
          h('span', { class: 'status', part: 'status' }, this.t(`status.${r.status}`))),
        r.downloadable ? h('button', { type: 'button', id: `download-${r.id}`, class: 'secondary', part: 'button download', style: 'margin-top:.5em', onclick: () => void this.download(r.id) }, this.t('download')) : null,
      )))
      : h('p', { class: 'muted' }, this.t('noRequests'));

    this.swap(h('section', { class: 'card stack', part: 'card', 'aria-labelledby': titleId },
      h('div', {}, h('h2', { id: titleId }, this.t('requestsTitle')), h('p', { class: 'muted' }, this.t('requestsIntro'))),
      form,
      h('div', {}, h('h3', { style: 'margin-bottom:.25em' }, this.t('yourRequests')), list),
    ));
  }

  private async submit(): Promise<void> {
    this.sending = true;
    this.formError = null;
    this.confirmation = null;
    this.render();
    try {
      const fields = this.type === 'nomination'
        ? { message: this.message || undefined, nominee_name: this.nomineeName, nominee_contact: this.nomineeContact }
        : { message: this.message || undefined };
      const request = await this.client.openRequest(this.type, fields);
      this.message = this.nomineeName = this.nomineeContact = '';
      this.confirmation = request.status !== 'completed' ? `${this.t('sent')} ${formatDate(request.due_at)}.`
        : request.downloadable ? this.t('accessReady') : this.t('requestDone');
      this.announce(this.confirmation);
      const overview = await this.client.overview();
      this.overview = overview;
      this.emit('sahmati:change', { request, overview });
    } catch (e) {
      this.formError = this.fail(e);
    } finally {
      this.sending = false;
      this.render();
    }
  }

  private async download(id: string): Promise<void> {
    try {
      const r = await this.client.request(id);
      const blob = new Blob([JSON.stringify(r.response?.export ?? r.response, null, 2)], { type: 'application/json' });
      const url = URL.createObjectURL(blob);
      const a = h('a', { href: url, download: `my-data-${id}.json` });
      this.root.append(a);
      a.click();
      a.remove();
      setTimeout(() => URL.revokeObjectURL(url), 1000);
    } catch (e) {
      this.fail(e);
    }
  }
}
