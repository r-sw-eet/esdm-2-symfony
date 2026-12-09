<?php

declare(strict_types=1);

namespace Esdm\Generator\Model;

/** An ESDM `policy`: a stateless reaction that sends its commands for each event it handles (0005). */
final class Policy
{
    /**
     * @param list<EventRef> $handles
     * @param list<CommandRef> $emits
     * @param string $mapping the text of the mapping (0005), from the config or the annotation; empty = the default convention
     * @param list<NamedRule> $constraints
     */
    public function __construct(
        public readonly string $name,
        public readonly string $domain,
        public readonly array $handles,
        public readonly array $emits,
        public readonly string $mapping = '',
        public readonly array $constraints = [],
    ) {
    }
}
