<?php

declare(strict_types=1);

namespace App\Shared\Rows;

interface ReadTables
{
    /** @return list<ReadTable> every read model of the app */
    public function all(): array;
}
