<?php

namespace Sahmati\Laravel\Notices;

/**
 * Per-request memo for NoticeManager::current(). Scoped, so it is dropped between
 * requests, queued jobs and Octane ticks; publishing a notice clears it.
 */
class NoticeMemo
{
    /** @var array<string, array{0: \Sahmati\Laravel\Models\Notice|null}> */
    public array $current = [];
}
