<?php

declare(strict_types=1);

namespace Esdm\Generator\Adapter\SymfonyPostgres;

use Esdm\Generator\Adapter\Symfony\PostgresSeam;
use Esdm\Generator\Adapter\Symfony\SymfonyAdapter;

/** The Symfony target on PostgreSQL: events in PostgreSQL, read models in MongoDB. */
final class SymfonyPostgresAdapter extends SymfonyAdapter
{
    /** The name the target had while it ran on an event-sourcing framework; still accepted. */
    public const FORMER_NAME = 'symfony-patchlevel-postgres';

    public function __construct()
    {
        parent::__construct(new PostgresSeam());
    }
}
