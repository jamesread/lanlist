<?php

declare(strict_types=1);

namespace Lanlist\Api\V1;

use Lanlist\Api\ApiException;

/**
 * Reads and checks the fields of a JSON body for the content API. Each reader records a problem
 * instead of throwing, so one response can list every bad field (ApiException::invalid()).
 *
 * A field that is absent is "not given": readers return $default (for PATCH, the current value).
 * null is allowed only where the reader says so.
 */
final class Input
{
    /** @var array<string, string> */
    private array $errors = [];

    /** @param array<string, mixed> $data */
    public function __construct(private readonly array $data)
    {
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->data);
    }

    /** Fields sent that the endpoint doesn't know: refused, so typos don't silently do nothing. */
    public function rejectUnknown(array $known): void
    {
        foreach (array_keys($this->data) as $name) {
            if (!in_array($name, $known, true)) {
                $this->errors[(string) $name] = 'Unknown field. Known fields: ' . implode(', ', $known) . '.';
            }
        }
    }

    public function string(string $name, int $min, int $max, mixed $default = null, bool $nullable = false): mixed
    {
        if (!$this->has($name)) {
            if ($min > 0 && $default === null && !$nullable) {
                $this->errors[$name] = 'Required.';
            }

            return $default;
        }

        $value = $this->data[$name];
        if ($value === null && $nullable) {
            return null;
        }

        if (!is_string($value)) {
            $this->errors[$name] = 'Must be a string.';

            return $default;
        }

        $value = trim($value);
        $length = mb_strlen($value);
        if ($length < $min || $length > $max) {
            $this->errors[$name] = $min > 0 ? 'Must be ' . $min . ' to ' . $max . ' characters.' : 'Must be at most ' . $max . ' characters.';

            return $default;
        }

        return $value === '' && $nullable ? null : $value;
    }

    /** An http(s) URL, or '' / null to clear it. */
    public function url(string $name, int $max, mixed $default = null): mixed
    {
        $value = $this->string($name, 0, $max, $default, true);

        if ($this->has($name) && is_string($value) && $value !== '' && !preg_match('#^https?://[^\s/$.?\#][^\s]*$#i', $value)) {
            $this->errors[$name] = 'Must be an http:// or https:// URL.';

            return $default;
        }

        return $value;
    }

    /** "YYYY-MM-DD HH:MM" (seconds optional) or "YYYY-MM-DD" (midnight); returned as "YYYY-MM-DD HH:MM:SS". */
    public function dateTime(string $name, mixed $default = null, bool $required = false): mixed
    {
        if (!$this->has($name)) {
            if ($required) {
                $this->errors[$name] = 'Required, as "YYYY-MM-DD HH:MM".';
            }

            return $default;
        }

        $value = $this->data[$name];
        if (is_string($value)) {
            $value = trim(str_replace('T', ' ', $value));
            foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'] as $format) {
                $date = \DateTimeImmutable::createFromFormat('!' . $format, $value, new \DateTimeZone('UTC'));
                if ($date !== false && $date->format($format) === $value) {
                    return $date->format('Y-m-d H:i:s');
                }
            }
        }

        $this->errors[$name] = 'Must be a date and time, as "YYYY-MM-DD HH:MM".';

        return $default;
    }

    /** A whole number in [$min, $max]; null allowed when $nullable. */
    public function int(string $name, int $min, int $max, mixed $default = null, bool $nullable = false, bool $required = false): mixed
    {
        if (!$this->has($name)) {
            if ($required) {
                $this->errors[$name] = 'Required.';
            }

            return $default;
        }

        $value = $this->data[$name];
        if ($value === null && $nullable) {
            return null;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', trim($value))) {
            $value = (int) trim($value);
        }

        if (!is_int($value) || $value < $min || $value > $max) {
            $this->errors[$name] = 'Must be a whole number from ' . $min . ' to ' . $max . ($nullable ? ', or null' : '') . '.';

            return $default;
        }

        return $value;
    }

    public function float(string $name, float $min, float $max, mixed $default = null, bool $required = false): mixed
    {
        if (!$this->has($name)) {
            if ($required) {
                $this->errors[$name] = 'Required.';
            }

            return $default;
        }

        $value = $this->data[$name];
        if (is_string($value) && is_numeric(trim($value))) {
            $value = (float) trim($value);
        }

        if ((!is_int($value) && !is_float($value)) || $value < $min || $value > $max) {
            $this->errors[$name] = 'Must be a number from ' . $min . ' to ' . $max . '.';

            return $default;
        }

        return (float) $value;
    }

    public function bool(string $name, mixed $default = null): mixed
    {
        if (!$this->has($name)) {
            return $default;
        }

        $value = $this->data[$name];
        if (is_bool($value)) {
            return $value;
        }

        if ($value === 0 || $value === 1) {
            return $value === 1;
        }

        $this->errors[$name] = 'Must be true or false.';

        return $default;
    }

    /**
     * One of $options' keys (the stored values). null clears it when '' is a key (meaning unknown).
     *
     * @param array<int|string, string> $options stored value => label
     */
    public function choice(string $name, array $options, mixed $default = null): mixed
    {
        if (!$this->has($name)) {
            return $default;
        }

        $value = $this->data[$name];
        if ($value === null && array_key_exists('', $options)) {
            return null;
        }

        foreach (array_keys($options) as $key) {
            if ($key !== '' && (string) $key === (string) $value && (is_int($value) || is_string($value))) {
                return $key;
            }
        }

        $described = [];
        foreach ($options as $key => $label) {
            $described[] = ($key === '' ? 'null' : json_encode($key)) . ' (' . $label . ')';
        }
        $this->errors[$name] = 'Must be one of: ' . implode(', ', $described) . '.';

        return $default;
    }

    public function error(string $name, string $message): void
    {
        $this->errors[$name] = $message;
    }

    public function hasError(string $name): bool
    {
        return isset($this->errors[$name]);
    }

    /** @throws ApiException 422 listing every problem found */
    public function check(): void
    {
        if ($this->errors !== []) {
            throw ApiException::invalid($this->errors);
        }
    }
}
