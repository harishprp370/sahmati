<?php

namespace Sahmati\Laravel\Events;

use Sahmati\Laravel\Models\Notice;

class NoticePublished extends SahmatiEvent
{
    public const NAME = 'notice.published';

    public function __construct(public readonly Notice $notice)
    {
        parent::__construct();
    }

    protected function payload(): array
    {
        return [
            'notice_id' => $this->notice->id,
            'version' => $this->notice->version,
            'purpose_keys' => $this->notice->purpose_keys,
        ];
    }
}
