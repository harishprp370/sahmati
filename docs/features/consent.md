# Consent

**Law:** s.6: consent must be free, specific, informed, unconditional and unambiguous, given by a clear affirmative action, as easy to withdraw as to give, and **the fiduciary must be able to prove it** (s.6(10)).

## The ledger

Every grant, denial and withdrawal is a new row: the purpose, the notice version shown, the source (`signup`, `banner`, `api`...), time, IP, user agent, and who acted (the person, a guardian, a nominee). Rows are never updated or deleted. The current state is the latest row.

::: code-group
```php [Laravel]
$user->consent('marketing')->grant('signup', ['ip' => $request->ip()]);
$user->consent('ads_tracking')->deny('signup');
$user->hasConsent('marketing');          // true
$user->consent('marketing')->withdraw();
$user->consentHistory();                 // the proof
```
```ts [Node]
await sahmati.consents.grant(user, 'marketing', { source: 'signup', ip: req.ip });
await sahmati.consents.deny(user, 'ads_tracking', { source: 'signup' });
await sahmati.has(user, 'marketing');    // true
await sahmati.consents.withdraw(user, 'marketing');
await sahmati.consents.history(user);    // the proof
```
:::

## Checking consent

A check says **no** when:

- the person never consented, denied, or withdrew;
- the purpose is `child_blocked` and the person is a child;
- an erasure request has restricted the person (unless a hold names the purpose);
- the database can't be read. Checks **fail closed**; set `consent.on_failure` to `cache` or `open` only if you're sure.

::: code-group
```php [Laravel]
Route::post('/newsletter', ...)->middleware('sahmati.consent:marketing');
```
```ts [Express]
app.post('/newsletter', requireConsent(sahmati, 'marketing'), handler);
```
```ts [Next.js]
export const POST = withConsent(getSahmati, 'marketing', handler, { principal });
```
:::

## Good practice the Act implies

- **No pre-ticked boxes.** The ready-made sign-up form and banner start unticked, and Reject is as prominent as Accept.
- **One purpose, one choice.** Bundling "terms and marketing" into a single box isn't specific consent.
- **Withdraw where you asked.** The privacy centre lets people withdraw with one click, wherever they consented.
- **Tell processors.** A withdrawal emits `consent.withdrawn` with the processors to tell (s.6(6)), and Sahmati can [notify them](/features/processors).
- **Earlier processing stays lawful** (s.6(5)): withdrawal stops future use; it doesn't undo the past.

## Guests

People who aren't signed in can answer the cookie banner. They get a random visitor cookie, and their choices are recorded against a `visitor` principal.
