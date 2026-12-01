<?php

declare(strict_types=1);

namespace SchoolOsAdapter\GoogleWorkspace;

/** Typed reads of decoded JSON. */
final class Json
{
    /**
     * @param array<mixed> $value
     * @return array<string,mixed>
     */
    public static function object(array $value): array
    {
        $object = [];
        foreach ($value as $name => $item) {
            $object[(string) $name] = $item;
        }
        return $object;
    }

    /** @return array<string,mixed> */
    public static function objectAt(mixed $value): array
    {
        return is_array($value) ? self::object($value) : [];
    }

    public static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /** @return array<string,string> a map's string values */
    public static function strings(mixed $value): array
    {
        $strings = [];
        foreach (is_array($value) ? $value : [] as $name => $item) {
            if (is_string($item)) {
                $strings[(string) $name] = $item;
            }
        }
        return $strings;
    }
}
