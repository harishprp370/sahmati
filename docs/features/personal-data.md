# Personal data

Sahmati can only export or erase data it knows about. You tell it where each person's data lives.

## Laravel

```php
use Sahmati\Laravel\Concerns\HasPersonalData;

class User extends Authenticatable
{
    use HasPersonalData;
    protected array $personalData = ['name', 'email', 'phone' => 'encrypt|mask'];

    public function anonymisedValue(string $field): mixed   // for NOT NULL / unique columns
    {
        return $field === 'email' ? "erased-{$this->id}@invalid.example" : null;
    }
}

Sahmati::personalData()
    ->model(User::class)
    ->model(Order::class, 'user_id')
    ->storage('uploads', disk: 's3', paths: ['avatars/{id}.jpg', 'documents/{id}/'])
    ->http('crm',
        export: 'https://crm.example.com/api/people/{id}',
        erase: 'https://crm.example.com/api/people/{id}',
        headers: ['Authorization' => 'Bearer '.config('services.crm.token')]);
```

`encrypt` stores the field with Laravel's encrypted cast; `mask` gives `$user->masked('phone')` (`••••••3210`). Storage works with any Laravel disk: S3, Google Cloud Storage, Azure Blob, R2, MinIO.

## Node.js

```ts
sahmati.personalData.register('users', {
  principalType: 'user',
  export: (ref) => db.selectFrom('users').select(['name', 'email']).where('id', '=', ref.id).execute(),
  erase: async (ref, skip) => {
    if (await skip(`users/${ref.id}`)) return [];   // under a hold, or already erased
    await db.updateTable('users').set({ name: 'Deleted user', email: null }).where('id', '=', ref.id).execute();
    return [`users/${ref.id}`];                     // what you erased
  },
});
```

A source can be anything: a table, files, another service. `erase` receives `skip(item)` and returns the items it erased, so held data is kept and nothing is erased twice.

## How erasure runs

- Source by source, outside any database transaction, with each source's result saved on the request.
- If a source fails, the request stays in progress and the person stays restricted. Retrying runs only the failed sources.
- Each item is recorded once in `sahmati_erasures`, so the retention job never repeats an erasure or reports it twice.
- Earlier access exports are wiped.

Rows are matched by person type as well as id, so `User 5` never touches `Admin 5`.
