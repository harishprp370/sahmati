# Re-notice existing users

**Law:** s.5(2). People who consented **before the Act applied** must be given a notice "as soon as reasonably practicable". You may keep processing until they withdraw.

If your app has users today, this is one of the first things to do once the Rules apply on 13 May 2027.

::: code-group
```php [Laravel]
$notice = Sahmati::notices()->publish(['marketing']);
Sahmati::notices()->deliver($notice, User::cursor(), 'email', function ($ref, $notice) {
    // send it however you like
});
Sahmati::notices()->acknowledge($notice, $user);   // when they open or accept it
```
```ts [Node]
const notice = await sahmati.notices.publish(['marketing']);
await sahmati.notices.deliver(notice, allUsers(), 'email', async (ref, notice) => {
  // send it however you like
});
await sahmati.notices.acknowledge(notice, user);
```
:::

- Each person gets each notice **once**: running it again, or on several servers, is safe.
- A failed send is released so the next run retries it.
- Deliveries and acknowledgements are recorded, which is your proof the notice went out.
- `principals` can be any iterable or async iterable, so you can stream millions of users.
