<?php
namespace Mortise\Live;

/** What a value looks like. "any" is what cannot be known while compiling; "null" is a missing value. */
final class Shape
{
    /** @param array<string, Shape> $fields of a record */
    public function __construct(
        public readonly string $kind,
        public readonly ?Shape $item = null,
        public readonly array $fields = [],
    ) {}

    public function __toString(): string
    {
        return match ($this->kind) {
            'list' => "[{$this->item}]",
            'record' => '{' . implode(', ', array_map(fn ($name, $field) => "$name: $field", array_keys($this->fields), $this->fields)) . '}',
            default => $this->kind,
        };
    }

    /** Why a reply or a file does not fit, naming the place; null when it does. */
    public function wrong(mixed $value, string $at): ?string
    {
        if ($value === null) {
            return null;
        }
        $fits = match ($this->kind) {
            'number' => is_int($value) || is_float($value),
            'text' => is_string($value),
            'bool' => is_bool($value),
            'list' => is_array($value) && array_is_list($value),
            'record' => $value instanceof \stdClass || (is_array($value) && ($value === [] || !array_is_list($value))),
            default => true,
        };
        if (!$fits) {
            return "$at is " . (is_array($value) && array_is_list($value) ? 'a list' : get_debug_type($value)) . ", not $this";
        }
        if ($this->kind === 'list') {
            foreach ($value as $i => $one) {
                if (($why = $this->item->wrong($one, "{$at}[$i]")) !== null) {
                    return $why;
                }
            }
        }
        $value = $this->kind === 'record' ? (array) $value : [];
        foreach ($this->fields as $name => $field) {
            $why = array_key_exists($name, $value) ? $field->wrong($value[$name], "$at.$name") : "$at.$name is missing";
            if ($why !== null) {
                return $why;
            }
        }

        return null;
    }

    /** A value from PHP, cut down to what is declared: a field that is not named never reaches the browser. */
    public function pick(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        $picked = match ($this->kind) {
            'number' => is_int($value) || is_float($value) ? (float) $value : null,
            'text' => is_string($value) ? $value : null,
            'bool' => is_bool($value) ? $value : null,
            'list' => is_array($value) ? array_map($this->item->pick(...), array_values($value)) : null,
            'record' => $this->record($value),
            default => $value,
        };

        return $picked ?? throw new \TypeError('Expected ' . $this . ', got ' . get_debug_type($value));
    }

    private function record(mixed $value): ?\stdClass
    {
        if (!is_array($value) && !is_object($value)) {
            return null;
        }
        // Only public properties of an object are read.
        $value = is_object($value) ? get_object_vars($value) : $value;
        $record = new \stdClass();
        foreach ($this->fields as $name => $shape) {
            $record->$name = $shape->pick($value[$name] ?? null);
        }

        return $record;
    }
}
