<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\SymfonyEventSourcingDb;

use Esdm\Generator\Adapter\Symfony\EsdbSeam;
use Esdm\Generator\Adapter\Symfony\SymfonyAdapter;

/** The Symfony target on EventSourcingDB. */
final class SymfonyEventSourcingDbAdapter extends SymfonyAdapter
{
    public function __construct()
    {
        parent::__construct(new EsdbSeam());
    }
}
