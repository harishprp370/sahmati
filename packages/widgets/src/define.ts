import { SahmatiBanner } from './banner.js';
import { SahmatiConsents } from './consents.js';
import { SahmatiPrivacyCentre } from './privacy-centre.js';
import { SahmatiRequests } from './requests.js';

/** Register the custom elements (safe to call more than once; no-op outside the browser). */
export function defineSahmatiElements(): void {
  if (typeof customElements === 'undefined') return;
  const els: [string, CustomElementConstructor][] = [
    ['sahmati-banner', SahmatiBanner],
    ['sahmati-consents', SahmatiConsents],
    ['sahmati-requests', SahmatiRequests],
    ['sahmati-privacy-centre', SahmatiPrivacyCentre],
  ];
  for (const [name, ctor] of els) if (!customElements.get(name)) customElements.define(name, ctor);
}
