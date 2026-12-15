<?php

namespace App\Services\Assistants;

use App\Enums\MediaType;

/** The arguments of a tool call, checked one by one (an error names the argument). */
final class ToolArguments
{
    /** @param array<string, mixed> $values */
    public function __construct(private array $values) {}

    public function string(string $key, int $max = 500): string
    {
        $value = $this->values[$key] ?? null;
        if (! is_string($value) || trim($value) === '') {
            throw new AssistantToolError("The argument {$key} is required (a text).");
        }

        return mb_substr(trim($value), 0, $max);
    }

    public function optionalString(string $key): ?string
    {
        $value = $this->values[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, 200) : null;
    }

    public function int(string $key, int $min = PHP_INT_MIN, int $max = PHP_INT_MAX, ?int $default = null): int
    {
        $value = $this->optionalInt($key, $min, $max);
        if ($value === null && $default === null) {
            throw new AssistantToolError("The argument {$key} is required (an integer).");
        }

        return $value ?? $default;
    }

    public function optionalInt(string $key, int $min = PHP_INT_MIN, int $max = PHP_INT_MAX): ?int
    {
        $value = $this->values[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value)) {
            $value = (int) $value;
        }
        if (! is_int($value) && ! (is_float($value) && floor($value) === $value)) {
            throw new AssistantToolError("The argument {$key} must be an integer.");
        }
        $value = (int) $value;
        if ($value < $min || $value > $max) {
            throw new AssistantToolError("The argument {$key} must be between {$min} and {$max}.");
        }

        return $value;
    }

    public function bool(string $key, bool $default): bool
    {
        $value = $this->values[$key] ?? null;

        return match (true) {
            $value === null => $default,
            is_bool($value) => $value,
            in_array($value, ['true', 1, '1'], true) => true,
            in_array($value, ['false', 0, '0'], true) => false,
            default => throw new AssistantToolError("The argument {$key} must be true or false."),
        };
    }

    /** @param list<string> $allowed */
    public function enum(string $key, array $allowed): string
    {
        $value = $this->values[$key] ?? null;
        if (! is_string($value) || ! in_array($value, $allowed, true)) {
            throw new AssistantToolError("The argument {$key} must be one of: ".implode(', ', $allowed).'.');
        }

        return $value;
    }

    /** "movie" or "tv" (also "show", "series", "film"). */
    public function type(bool $required = true): ?MediaType
    {
        $value = $this->values['type'] ?? null;
        if ($value === null && ! $required) {
            return null;
        }
        $value = is_string($value) ? strtolower(trim($value)) : null;
        $value = match ($value) {
            'film' => 'movie',
            'show', 'series', 'serie', 'tv_show', 'tvshow' => 'tv',
            default => $value,
        };

        return MediaType::tryFrom((string) $value)
            ?? throw new AssistantToolError('The argument type must be "movie" or "tv".');
    }

    public function id(): int
    {
        return $this->int('id', min: 1);
    }

    public function page(): int
    {
        return $this->int('page', min: 1, max: 1000, default: 1);
    }

    public function country(): string
    {
        $value = $this->values['country'] ?? null;
        if ($value === null) {
            return strtoupper((string) config('services.tmdb.region', 'FR'));
        }
        if (! is_string($value) || ! preg_match('/^[A-Za-z]{2}$/', $value)) {
            throw new AssistantToolError('The argument country must be a 2-letter code, e.g. "FR".');
        }

        return strtoupper($value);
    }
}
