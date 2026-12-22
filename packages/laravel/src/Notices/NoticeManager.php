<?php

namespace Sahmati\Laravel\Notices;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Sahmati\Laravel\Events\NoticeDelivered;
use Sahmati\Laravel\Events\NoticePublished;
use Sahmati\Laravel\Exceptions\SahmatiException;
use Sahmati\Laravel\Models\Notice;
use Sahmati\Laravel\Models\NoticeDelivery;
use Sahmati\Laravel\Purposes\PurposeRegistry;
use Sahmati\Laravel\Support\InsertOnce;
use Sahmati\Laravel\Support\PrincipalRef;

/**
 * Publishes versioned notices (Rule 3, s.5) and finds the current one.
 */
class NoticeManager
{
    public function __construct(
        private PurposeRegistry $purposes,
        private Repository $config,
        private Dispatcher $events,
    ) {}

    /**
     * Publish a notice for one or more purposes (N-1, N-2).
     *
     * @param  list<string>  $purposeKeys
     * @param  array{body?: string, locale?: string, withdraw_url?: string, rights_url?: string, complaint_info?: string, contact?: string}  $overrides
     */
    public function publish(array $purposeKeys, array $overrides = []): Notice
    {
        $purposeKeys = array_values(array_unique($purposeKeys));
        sort($purposeKeys);
        $definitions = array_map(fn ($key) => $this->purposes->get($key), $purposeKeys);

        $dataItems = array_values(array_unique(array_merge(...array_map(fn ($p) => $p['data_items'] ?? [], $definitions))));
        $locale = $overrides['locale'] ?? $this->config->get('sahmati.locale', 'en');

        $fields = [
            'withdraw_url' => $overrides['withdraw_url'] ?? $this->config->get('sahmati.urls.withdraw'),
            'rights_url' => $overrides['rights_url'] ?? $this->config->get('sahmati.urls.rights'),
            'complaint_info' => $overrides['complaint_info'] ?? $this->config->get('sahmati.complaint_info'),
            'contact' => $overrides['contact'] ?? $this->config->get('sahmati.contact'),
        ];

        $missing = array_keys(array_filter($fields, fn ($v) => blank($v)));
        foreach ($definitions as $p) {
            if (blank($p['description'] ?? null)) {
                $missing[] = "purposes.{$p['key']}.description";
            }
        }
        if ($dataItems === []) {
            $missing[] = 'data_items';
        }
        if ($missing !== []) {
            throw SahmatiException::make(
                SahmatiException::NOTICE_INCOMPLETE,
                'Notice is missing required fields (Rule 3): '.implode(', ', $missing),
            );
        }

        // (scope_hash, version) is unique: if another publish takes the version first, take the next.
        $scopeHash = self::scopeHash($locale, $purposeKeys);
        for ($attempt = 0; ; $attempt++) {
            $version = 1 + (int) Notice::query()->where('scope_hash', $scopeHash)->max('version');
            try {
                $notice = DB::transaction(fn () => Notice::query()->create($fields + [
                    'purpose_keys' => $purposeKeys,
                    'scope_hash' => $scopeHash,
                    'version' => $version,
                    'locale' => $locale,
                    'body' => $overrides['body'] ?? $this->defaultBody($definitions, $dataItems, $fields),
                    'data_items' => $dataItems,
                    'published_at' => now(),
                ]));
                break;
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 4) {
                    throw $e;
                }
            }
        }

        $this->events->dispatch(new NoticePublished($notice));

        return $notice;
    }

    /**
     * The key notice versions are counted under: one locale and one set of purposes. Same as
     * the Node package's.
     *
     * @param  list<string>  $purposeKeys
     */
    public static function scopeHash(string $locale, array $purposeKeys): string
    {
        $keys = array_values(array_unique(array_map('strval', $purposeKeys)));
        sort($keys, SORT_STRING);

        return hash('sha256', $locale."\n".implode(',', $keys));
    }

    /** Latest published notice covering the purpose, in the locale or falling back to English (N-3). */
    public function current(string $purposeKey, ?string $locale = null): ?Notice
    {
        $locale ??= $this->config->get('sahmati.locale', 'en');

        $memo = app(NoticeMemo::class);

        return ($memo->current["{$locale}\0{$purposeKey}"] ??= [$this->findCurrent($purposeKey, $locale)])[0];
    }

    private function findCurrent(string $purposeKey, string $locale): ?Notice
    {
        foreach (array_unique([$locale, 'en']) as $try) {
            // The newest published notice listing this purpose, found in SQL.
            $notice = Notice::query()
                ->whereNotNull('published_at')
                ->where('locale', $try)
                // A text match, not whereJsonContains (that breaks on SQLite with a prefixed
                // connection). LIKE escapes differ between databases, so '_' and '%' stay
                // wildcards and covers() picks the first notice that really lists the purpose.
                ->where('purpose_keys', 'like', '%'.json_encode($purposeKey).'%')
                ->orderByDesc('published_at')
                ->orderByDesc('version')
                ->cursor()
                ->first(fn (Notice $n) => $n->covers($purposeKey));

            if ($notice !== null) {
                return $notice;
            }
        }

        return null;
    }

    /**
     * Re-notice campaign (s.5(2), RN-1): send a notice to people who consented before
     * the law applied. Each person gets it once; $send does the actual sending.
     *
     * @param  iterable<Model|PrincipalRef|array>  $principals
     * @param  callable(PrincipalRef, Notice): void|null  $send
     * @return int deliveries made
     */
    public function deliver(Notice $notice, iterable $principals, string $channel = 'email', ?callable $send = null): int
    {
        $count = 0;
        foreach ($principals as $principal) {
            $ref = PrincipalRef::from($principal);
            $already = NoticeDelivery::query()
                ->where('notice_id', $notice->id)->where($ref->columns())->exists();
            if ($already) {
                continue;
            }

            // Claim first (unique index), so a parallel run can't send twice.
            $claimed = InsertOnce::into(NoticeDelivery::query(), $ref->columns() + [
                'id' => (string) Str::ulid(),
                'notice_id' => $notice->id,
                'channel' => $channel,
                'sent_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if (! $claimed) {
                continue;
            }
            $delivery = NoticeDelivery::query()->where('notice_id', $notice->id)->where($ref->columns())->first();

            if ($send) {
                try {
                    $send($ref, $notice);
                } catch (\Throwable $e) {
                    $delivery->delete();   // not sent: allow a retry
                    throw $e;
                }
            }
            $this->events->dispatch(new NoticeDelivered($ref, $delivery));
            $count++;
        }

        return $count;
    }

    /** The person opened or confirmed the notice. */
    public function acknowledge(Notice $notice, Model|PrincipalRef|array $principal): void
    {
        NoticeDelivery::query()
            ->where('notice_id', $notice->id)
            ->where(PrincipalRef::from($principal)->columns())
            ->whereNull('acknowledged_at')
            ->update(['acknowledged_at' => now()]);
    }

    public function find(string $id): ?Notice
    {
        return Notice::query()->whereNotNull('published_at')->find($id);
    }

    private function defaultBody(array $definitions, array $dataItems, array $fields): string
    {
        $lines = ['## How we use your personal data', ''];
        foreach ($definitions as $p) {
            $lines[] = "**{$p['name']}**: {$p['description']}";
            $lines[] = '';
        }
        $lines[] = 'Data we use: '.implode(', ', $dataItems).'.';
        $lines[] = '';
        $lines[] = "Withdraw your consent any time: {$fields['withdraw_url']}";
        $lines[] = "Use your rights (access, correction, erasure, grievance, nomination): {$fields['rights_url']}";
        $lines[] = $fields['complaint_info'];
        $lines[] = "Questions: {$fields['contact']}";

        return implode("\n", $lines);
    }
}
