<?php

namespace Sahmati\Laravel\Processors;

use Sahmati\Laravel\Models\ProcessorNotification;

/**
 * Custom way to tell a processor, e.g. call their SDK:
 * config('sahmati.processors.stripe.notify') = ['class' => App\Privacy\TellStripe::class]
 *
 * Throw to signal failure; the send is retried.
 */
interface Notifier
{
    public function notify(ProcessorNotification $notification): void;
}
