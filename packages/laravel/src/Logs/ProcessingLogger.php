<?php

namespace Sahmati\Laravel\Logs;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model as Eloquent;
use Sahmati\Laravel\Events\DataShared;
use Sahmati\Laravel\Holds\HoldManager;
use Sahmati\Laravel\Models\ProcessingLog;
use Sahmati\Laravel\Models\SharingLog;
use Sahmati\Laravel\Support\PrincipalRef;

/**
 * Processing and sharing logs (Rule 6(1)(c), s.11(1)(b)).
 * Each entry keeps a one-year hold on the logged resource (Rule 8(3), H-1).
 */
class ProcessingLogger
{
    public const ACTIONS = ['read', 'create', 'update', 'delete', 'export', 'share'];

    public function __construct(
        private HoldManager $holds,
        private Dispatcher $events,
        private Config $config,
    ) {}

    /** @param list<string> $fields */
    public function log(
        Eloquent|PrincipalRef|array $principal,
        string $action,
        ?string $purpose = null,
        ?string $resource = null,
        array $fields = [],
        ?string $actor = null,
    ): ProcessingLog {
        $ref = PrincipalRef::from($principal);

        $log = ProcessingLog::query()->create($ref->columns() + [
            'actor' => $actor ?? (string) (auth()->id() ?? 'system'),
            'action' => $action,
            'purpose_key' => $purpose,
            'resource' => $resource,
            'fields' => $fields ?: null,
            'at' => now(),
        ]);

        $this->holds->extendLogHold($ref, $resource, now()->addDays((int) $this->config->get('sahmati.retention.log_hold_days', 365)));

        return $log;
    }

    /**
     * Record that personal data was shared with a processor or another fiduciary (L-1).
     *
     * @param  list<string>  $dataItems
     */
    public function share(
        Eloquent|PrincipalRef|array $principal,
        string $recipientId,
        array $dataItems,
        ?string $purpose = null,
        string $recipientKind = 'processor',
    ): SharingLog {
        $ref = PrincipalRef::from($principal);

        $this->log($ref, 'share', $purpose, "share/{$recipientId}", $dataItems);

        $sharing = SharingLog::query()->create($ref->columns() + [
            'recipient_id' => $recipientId,
            'recipient_kind' => $recipientKind,
            'data_items' => $dataItems,
            'purpose_key' => $purpose,
            'at' => now(),
        ]);

        $this->events->dispatch(new DataShared($ref, $sharing));

        return $sharing;
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, SharingLog> */
    public function sharingFor(Eloquent|PrincipalRef|array $principal): \Illuminate\Database\Eloquent\Collection
    {
        return SharingLog::query()->where(PrincipalRef::from($principal)->columns())->orderBy('at')->get();
    }
}
