<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Prompt;

use function array_key_exists;
use function explode;
use function is_array;
use function is_bool;
use function is_scalar;
use function preg_replace_callback;
use function trim;

/**
 * Renders text templates containing {{variable}} or {{variable|fallback}} placeholders
 * safely without arbitrary code execution.
 */
final class TemplateRenderer
{
    /**
     * @param array<string, mixed> $variables
     */
    public static function render(string $template, array $variables): string
    {
        if ($template === '') {
            return '';
        }

        return (string) preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_.-]+)(?:\|([^}]*))?\s*\}\}/',
            static function (array $matches) use ($variables): string {
                $path = $matches[1];
                $fallback = $matches[2] ?? '';
                $value = self::resolvePath($variables, $path);

                if ($value === null || $value === '') {
                    return $fallback;
                }

                if (is_bool($value)) {
                    return $value ? 'true' : 'false';
                }

                return is_scalar($value) ? trim((string) $value) : $fallback;
            },
            $template,
        );
    }

    /**
     * @param array<string, mixed> $variables
     */
    private static function resolvePath(array $variables, string $path): mixed
    {
        if (array_key_exists($path, $variables)) {
            return $variables[$path];
        }

        $segments = explode('.', $path);
        $current = $variables;
        foreach ($segments as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return null;
            }
            $current = $current[$segment];
        }

        return $current;
    }
}
