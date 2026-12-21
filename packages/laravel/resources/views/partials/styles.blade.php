@once
<style>
/* Sahmati UI. Override any --sahmati-* variable in your own CSS. */
.sahmati { --sahmati-ink:#1c2430; --sahmati-muted:#5d6b7a; --sahmati-line:#dde3ea; --sahmati-bg:#fff;
  --sahmati-accent:#0b6e4f; --sahmati-accent-ink:#fff; --sahmati-danger:#a4462a; --sahmati-soft:#f4f6f8; --sahmati-radius:8px;
  color:var(--sahmati-ink); font:15px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif; }
.sahmati *{box-sizing:border-box}
.sahmati a{color:var(--sahmati-accent)} .sahmati .s-btn{text-decoration:none}
.sahmati .s-wrap{max-width:900px;margin:0 auto;padding:24px 16px}
.sahmati .s-card{background:var(--sahmati-bg);border:1px solid var(--sahmati-line);border-radius:var(--sahmati-radius);padding:18px 20px;margin-bottom:16px}
.sahmati h1{font-size:22px;margin:0 0 6px} .sahmati h2{font-size:17px;margin:0 0 10px}
.sahmati .s-muted{color:var(--sahmati-muted);font-size:13px}
.sahmati .s-btn{display:inline-block;background:var(--sahmati-accent);color:var(--sahmati-accent-ink);border:1px solid var(--sahmati-accent);border-radius:6px;padding:7px 14px;font:inherit;cursor:pointer;text-decoration:none;line-height:1.3}
.sahmati .s-btn.s-outline{background:var(--sahmati-bg);color:var(--sahmati-ink);border-color:var(--sahmati-line)}
.sahmati .s-btn.s-danger{background:var(--sahmati-danger);border-color:var(--sahmati-danger)}
.sahmati .s-btn:focus-visible,.sahmati input:focus-visible,.sahmati select:focus-visible,.sahmati textarea:focus-visible{outline:3px solid color-mix(in srgb,var(--sahmati-accent) 40%,transparent);outline-offset:1px}
.sahmati table{width:100%;border-collapse:collapse;font-size:14px}
.sahmati th,.sahmati td{text-align:left;padding:8px;border-bottom:1px solid var(--sahmati-line);vertical-align:top}
.sahmati th{font-weight:600;color:var(--sahmati-muted);font-size:13px}
.sahmati .s-pill{display:inline-block;padding:1px 8px;border-radius:10px;font-size:12px;background:var(--sahmati-soft)}
.sahmati .s-ok{background:#e3f3ec;color:#0b6e4f} .sahmati .s-no{background:#f8e9e4;color:#a4462a} .sahmati .s-warn{background:#fdf3dc;color:#7a5600}
.sahmati .s-flash{padding:10px 14px;border-radius:6px;margin-bottom:16px;background:#e3f3ec}
.sahmati .s-flash.s-error{background:#f8e9e4}
.sahmati label{display:block;font-weight:600;font-size:14px;margin:10px 0 4px}
.sahmati input[type=text],.sahmati input[type=email],.sahmati input[type=number],.sahmati input[type=datetime-local],.sahmati select,.sahmati textarea{width:100%;padding:8px;border:1px solid var(--sahmati-line);border-radius:6px;font:inherit;background:var(--sahmati-bg);color:inherit}
.sahmati .s-row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.sahmati .s-notice{background:var(--sahmati-soft);border-left:3px solid var(--sahmati-accent);padding:4px 14px;font-size:14px}
.sahmati .s-notice h1,.sahmati .s-notice h2,.sahmati .s-notice h3{font-size:15px;margin:12px 0 4px}
.sahmati .s-choice{display:flex;gap:10px;align-items:flex-start;padding:10px 0;border-bottom:1px solid var(--sahmati-line);font-weight:400}
.sahmati .s-choice:last-child{border-bottom:0}
.sahmati .s-choice input{margin-top:4px}
.sahmati nav.s-tabs{display:flex;gap:16px;margin-bottom:16px}
.sahmati nav.s-tabs a{color:var(--sahmati-muted);text-decoration:none} .sahmati nav.s-tabs a[aria-current]{color:var(--sahmati-ink);font-weight:600}
.sahmati form.s-inline{display:inline}
.sahmati-banner{position:fixed;left:16px;right:16px;bottom:16px;z-index:9999;max-width:760px;margin:0 auto;box-shadow:0 6px 24px rgba(0,0,0,.12)}
.sahmati-banner .s-card{margin:0}
.sahmati-banner details summary{cursor:pointer;color:var(--sahmati-muted);font-size:14px;margin-top:8px}
@media (prefers-color-scheme: dark){ .sahmati.s-dark-auto{--sahmati-ink:#e6e9ee;--sahmati-muted:#9aa6b2;--sahmati-line:#2e3742;--sahmati-bg:#161b22;--sahmati-soft:#1f2630} }
</style>
@endonce
