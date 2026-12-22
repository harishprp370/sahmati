<?php

namespace Sahmati\Laravel\Models;

use Carbon\CarbonInterface;
use LogicException;
use Sahmati\Laravel\Notices\NoticeMemo;

/**
 * A versioned notice (Rule 3). Published notices are immutable (N-2).
 *
 * @property list<string> $purpose_keys
 * @property int $version
 * @property string $locale
 * @property string $body
 * @property list<string> $data_items
 * @property string $withdraw_url
 * @property string $rights_url
 * @property string $complaint_info
 * @property string $contact
 * @property CarbonInterface|null $published_at
 */
class Notice extends Model
{
    protected string $baseTable = 'notices';

    /** Internal: the version key (locale + purposes). */
    protected $hidden = ['scope_hash'];

    protected $casts = [
        'purpose_keys' => 'array',
        'data_items' => 'array',
        'version' => 'integer',
        'published_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::updating(function (Notice $notice) {
            if ($notice->getOriginal('published_at') !== null) {
                throw new LogicException('Published notices cannot be changed; publish a new version (N-2).');
            }
        });
        // A new or newly published notice may be the current one now.
        static::saved(function () {
            if (app()->resolved(NoticeMemo::class)) {
                app(NoticeMemo::class)->current = [];
            }
        });
    }

    public function covers(string $purposeKey): bool
    {
        return in_array($purposeKey, $this->purpose_keys, true);
    }
}
