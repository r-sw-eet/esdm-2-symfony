<?php

declare(strict_types=1);

namespace Esdm\Generator\Rules;

use Esdm\Generator\Feel\Feel;
use Esdm\Generator\Feel\Type;
use Esdm\Generator\Model\Findings;
use Esdm\Generator\Model\NamedRule;

/**
 * The named rules of a document that are compiled one by one (0002): FEEL ones are checked, prose ones are named.
 *
 * @phpstan-type CompiledRule array{name: string, node: array<string, mixed>}
 */
final class NamedRules
{
    /**
     * @param list<NamedRule> $rules
     * @param list<array<string, array<string, mixed>>> $scopes one per event the rules are asked about
     * @return list<CompiledRule>
     */
    public static function compiled(string $where, string $what, array $rules, array $scopes, Findings $findings): array
    {
        $out = [];
        foreach ($rules as $rule) {
            if (!$rule->feel) {
                $findings->warning(sprintf('0002 W1: %s: %s "%s" is prose, so it is not compiled', $where, $what, $rule->name));
                continue;
            }
            // each scope on its own, then the common one: that last check tells the filters their names
            $errors = [];
            foreach (count($scopes) < 2 ? [] : $scopes as $scope) {
                array_push($errors, ...Feel::read($rule->rule, $scope, 'predicate')[1]);
            }
            [$node, $own] = Feel::read($rule->rule, Type::common($scopes), 'predicate');
            foreach (array_unique([...$errors, ...$own]) as $error) {
                $findings->error(sprintf('%s: %s: %s "%s": %s', Feel::code($node, $error), $where, $what, $rule->name, $error));
            }
            if ($node !== null) {
                $out[] = ['name' => $rule->name, 'node' => $node];
            }
        }

        return $out;
    }
}
