// React wrappers. Work with React 18 and 19.
//
//   import { ConsentBanner, PrivacyCentre } from '@sahmati/widgets/react';
//   <ConsentBanner api="/api/privacy" onChange={(state) => loadAnalytics(state)} />

import { createElement, forwardRef, useEffect, useImperativeHandle, useRef, type CSSProperties, type ReactElement, type Ref } from 'react';
import type { SahmatiElement } from './base.js';
import type { SahmatiBanner } from './banner.js';
import type { BannerState, Overview, RequestSummary, SahmatiClient } from './client.js';
import { defineSahmatiElements } from './define.js';
import type { Labels } from './labels.js';

export interface WidgetProps<Detail> {
  /** API base, default "/api/privacy". */
  api?: string;
  /** A configured client (custom headers, bearer token, fetch). Overrides `api`. */
  client?: SahmatiClient;
  /** Override any text. */
  labels?: Partial<Labels>;
  onChange?: (detail: Detail) => void;
  onError?: (detail: { error: unknown; message: string }) => void;
  className?: string;
  style?: CSSProperties;
}

export interface BannerProps extends WidgetProps<BannerState> {
  /** "bottom" (fixed, default) or "inline". */
  position?: 'bottom' | 'inline';
  /** Show even after the person has decided. */
  always?: boolean;
}

export interface BannerHandle {
  /** Show the banner again so the person can change their choices. */
  open(): void;
}

function useWidget<E extends SahmatiElement, D>(props: WidgetProps<D>) {
  const ref = useRef<E | null>(null);
  const { client, labels, onChange, onError } = props;

  useEffect(() => {
    defineSahmatiElements();
  }, []);
  useEffect(() => {
    if (ref.current && client) ref.current.client = client;
  }, [client]);
  useEffect(() => {
    if (ref.current && labels) ref.current.labels = labels;
  }, [labels]);
  useEffect(() => {
    const el = ref.current;
    if (!el) return;
    const change = (e: Event) => {
      if (e.target === el) onChange?.((e as CustomEvent).detail);
    };
    const error = (e: Event) => onError?.((e as CustomEvent).detail);
    el.addEventListener('sahmati:change', change);
    el.addEventListener('sahmati:error', error);
    return () => {
      el.removeEventListener('sahmati:change', change);
      el.removeEventListener('sahmati:error', error);
    };
  }, [onChange, onError]);
  return ref;
}

function hostProps(props: WidgetProps<any>, ref: unknown, extra: Record<string, unknown> = {}) {
  // With a client, `api` is left off so the element doesn't build its own client and fetch twice.
  return { ref, api: props.client ? undefined : props.api, className: props.className, style: props.style, ...extra };
}

// Custom elements must be defined before React attaches them, or the first render won't upgrade.
defineSahmatiElements();

export const ConsentBanner = forwardRef(function ConsentBanner(props: BannerProps, handle: Ref<BannerHandle>): ReactElement {
  const ref = useWidget<SahmatiBanner, BannerState>(props);
  useImperativeHandle(handle, () => ({ open: () => ref.current?.open() }), [ref]);
  return createElement('sahmati-banner', hostProps(props, ref, { position: props.position, always: props.always ? '' : undefined }));
});

export function ConsentSettings(props: WidgetProps<Overview>): ReactElement {
  const ref = useWidget<SahmatiElement, Overview>(props);
  return createElement('sahmati-consents', hostProps(props, ref));
}

export function RightsRequests(props: WidgetProps<{ request: RequestSummary; overview: Overview }>): ReactElement {
  const ref = useWidget<SahmatiElement, { request: RequestSummary; overview: Overview }>(props);
  return createElement('sahmati-requests', hostProps(props, ref));
}

export function PrivacyCentre(props: WidgetProps<unknown>): ReactElement {
  const ref = useWidget<SahmatiElement, unknown>(props);
  return createElement('sahmati-privacy-centre', hostProps(props, ref));
}

export { SahmatiClient } from './client.js';
