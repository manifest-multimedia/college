<?php

namespace App\Services\Exams;

final class UniqueQuestionSelector
{
    public function select(array $groups, callable $identity, array $excluded, bool $randomize, int $limit)
    {
        $pools = [];
        $slots = [];
        foreach ($groups as $index => $group) {
            $pool = $group['questions']->reject(fn ($q) => isset($excluded[$identity($q)]))->unique($identity)->values();
            if ($randomize && $group['quota'] < $pool->count()) {
                $pool = $pool->shuffle();
            }
            $pools[$index] = $pool->keyBy($identity)->all();
            for ($i = 0; $i < min($group['quota'], $pool->count()); $i++) {
                $slots[] = $index;
            }
        }

        // Augmenting paths allow earlier selections to move when a later group
        // needs the same identity. Each identity can occupy only one slot.
        $owners = [];
        $assigned = [];
        $match = function ($slot, &$visited) use (&$match, &$owners, &$assigned, $slots, $pools) {
            foreach ($pools[$slots[$slot]] as $key => $question) {
                if (isset($visited[$key])) {
                    continue;
                }
                $visited[$key] = true;
                if (! isset($owners[$key]) || $match($owners[$key], $visited)) {
                    $owners[$key] = $slot;
                    $assigned[$slot] = $question;
                    return true;
                }
            }
            return false;
        };

        foreach ($slots as $slot => $group) {
            $visited = [];
            $match($slot, $visited);
            if ($limit > 0 && count($assigned) >= $limit) {
                break;
            }
        }

        $result = collect();
        foreach ($groups as $index => $group) {
            $selected = collect($assigned)->filter(fn ($q, $slot) => $slots[$slot] === $index);
            $selected = $randomize && $group['shuffle'] ? $selected->shuffle() : $selected->sortBy('id');
            $result = $result->concat($selected);
        }
        return $result->values();
    }
}
