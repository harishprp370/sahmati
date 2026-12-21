<?php

namespace Sahmati\Laravel\Events;

use Sahmati\Laravel\Support\PrincipalRef;

/**
 * Personal data was anonymised or deleted (R-3, H-3). Tell the listed
 * processors to erase their copies too (s.8(7)(b)).
 */
class PrincipalErased extends SahmatiEvent
{
    public const NAME = 'principal.erased';

    /**
     * @param  list<string>  $items  resources anonymised or deleted ("customers/1")
     * @param  list<string>  $processors
     */
    public function __construct(PrincipalRef $principal, public readonly array $items, public readonly array $processors)
    {
        parent::__construct($principal);
    }

    protected function payload(): array
    {
        return ['items' => $this->items, 'processors' => $this->processors];
    }
}
