<?php

namespace PHPNomad\Cache\Interfaces;

/** A strategy or policy can explicitly bypass read-through caching for every context. */
interface DisablesCacheReads
{
    public function readsDisabled(): bool;
}
