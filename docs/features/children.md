# Children and guardians

**Law:** s.9, Rules 10–12. A child is anyone under 18.

- Processing a child's data needs **verifiable consent of a parent** (s.9(1)), and the parent must be an identifiable adult (Rule 10).
- **No tracking, behavioural monitoring or targeted advertising directed at children** (s.9(3)).
- A person with a disability acts through a lawful guardian appointed by a court or authority (Rule 11).
- Some bodies and purposes are exempt (Rule 12, Fourth Schedule): health services, education, crèches, school transport and others.

## How Sahmati handles it

::: code-group
```php [Laravel]
Sahmati::principals()->markChild($child);
$guardian = Sahmati::principals()->addGuardian($child, $parent, 'parent', 'digilocker', verified: true);

$child->consent('marketing')->grant(options: ['actor' => 'guardian', 'actor_ref' => $guardian->id]);
$child->consent('ads_tracking')->grant();   // CHILD_BLOCKED_PURPOSE
```
```ts [Node]
await sahmati.principals.markChild(child);
const guardian = await sahmati.principals.addGuardian(child, parent, { kind: 'parent', method: 'digilocker', verified: true });

await sahmati.consents.grant(child, 'marketing', { actor: 'guardian', actor_ref: guardian.id });
await sahmati.consents.grant(child, 'ads_tracking');   // CHILD_BLOCKED_PURPOSE
```
:::

- Consent for a child must come from a **verified** guardian (`CHILD_NEEDS_GUARDIAN` otherwise).
- Purposes marked `child_blocked` are refused for children, whoever asks.
- The verification method is recorded: `existing_record`, `self_declared_details`, `virtual_token`, `digilocker` (Rule 10), or the appointing body for a disability guardian (Rule 11).
- A purpose can carry a Fourth Schedule exemption reference, which lets it run for children where the Rules allow.

::: warning You verify
Sahmati records how a guardian was verified; it doesn't verify anyone. Use DigiLocker, an existing verified adult account, or another method the Rules accept. Sahmati also doesn't read dates of birth: mark children yourself.
:::
