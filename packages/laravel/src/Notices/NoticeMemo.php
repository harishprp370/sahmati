<?php

namespace Sahmati\Laravel\Notices;

use Sahmati\Laravel\Models\Notice;

/**
 * Per-request memo for NoticeManager::current(). Scoped, so it is dropped between
 * requests, queued jobs and Octane ticks; publishing a notice clears it.
 */
class NoticeMemo
{
    /** @var array<string, array{0: Notice|null}> */
    public array $current = [];
}
