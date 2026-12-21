// Theme with CSS custom properties on the element or any ancestor, e.g.
//   sahmati-banner { --sahmati-accent: #0b5; --sahmati-radius: 4px; }
// or style parts: sahmati-banner::part(button) { ... }

export const baseStyles = `
:host {
  --_accent: var(--sahmati-accent, #1d4ed8);
  --_accent-fg: var(--sahmati-accent-fg, #fff);
  --_bg: var(--sahmati-bg, #fff);
  --_fg: var(--sahmati-fg, #111827);
  --_muted: var(--sahmati-muted, #4b5563);
  --_border: var(--sahmati-border, #d1d5db);
  --_danger: var(--sahmati-danger, #b91c1c);
  --_radius: var(--sahmati-radius, 8px);
  display: block;
  font-family: var(--sahmati-font, system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans", sans-serif);
  font-size: var(--sahmati-font-size, 15px);
  line-height: 1.5;
  color: var(--_fg);
}
:host([hidden]) { display: none; }
* { box-sizing: border-box; }
h2 { font-size: 1.15em; margin: 0 0 .4em; }
h3 { font-size: 1em; margin: 0; }
p { margin: 0 0 .6em; }
.muted { color: var(--_muted); font-size: .9em; }
.card { background: var(--_bg); border: 1px solid var(--_border); border-radius: var(--_radius); padding: 1em 1.1em; }
.row { display: flex; gap: .75em; align-items: flex-start; justify-content: space-between; }
.stack > * + * { margin-top: .75em; }
.list { list-style: none; margin: 0; padding: 0; }
.list > li { padding: .75em 0; border-top: 1px solid var(--_border); }
.list > li:first-child { border-top: 0; }
.actions { display: flex; flex-wrap: wrap; gap: .5em; margin-top: .75em; }
button, .button {
  font: inherit; cursor: pointer; border-radius: var(--_radius); padding: .5em 1em;
  border: 1px solid var(--_accent); background: var(--_accent); color: var(--_accent-fg);
  min-height: 2.5em;
}
button.secondary { background: transparent; color: var(--_accent); }
button.link { background: none; border: 0; padding: 0; min-height: 0; color: var(--_accent); text-decoration: underline; }
button:disabled { opacity: .55; cursor: not-allowed; }
button:focus-visible, input:focus-visible, select:focus-visible, textarea:focus-visible {
  outline: 3px solid color-mix(in srgb, var(--_accent) 45%, transparent); outline-offset: 2px;
}
label { display: block; font-weight: 600; margin-bottom: .25em; }
input[type=text], select, textarea {
  font: inherit; width: 100%; padding: .5em .6em; border: 1px solid var(--_border); border-radius: var(--_radius);
  background: var(--_bg); color: var(--_fg);
}
textarea { min-height: 5em; resize: vertical; }
.check { display: flex; gap: .6em; align-items: flex-start; font-weight: 400; }
.check input { margin-top: .3em; width: 1.1em; height: 1.1em; accent-color: var(--_accent); }
.switch { appearance: none; width: 2.6em; height: 1.5em; border-radius: 1em; background: var(--_border); position: relative; cursor: pointer; flex: none; margin: .1em 0 0; transition: background .15s; }
.switch::after { content: ""; position: absolute; top: .2em; left: .2em; width: 1.1em; height: 1.1em; border-radius: 50%; background: #fff; transition: transform .15s; }
.switch:checked { background: var(--_accent); }
.switch:checked::after { transform: translateX(1.1em); }
.switch:disabled { opacity: .5; cursor: not-allowed; }
.notice { white-space: pre-wrap; background: color-mix(in srgb, var(--_fg) 4%, var(--_bg)); padding: .75em; border-radius: var(--_radius); font-size: .9em; max-height: 16em; overflow: auto; }
.status { font-size: .85em; padding: .1em .55em; border-radius: 1em; border: 1px solid var(--_border); white-space: nowrap; }
.error { color: var(--_danger); }
.sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
@media (prefers-reduced-motion: reduce) { * { transition: none !important; } }
`;
