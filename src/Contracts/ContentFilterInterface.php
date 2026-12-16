<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Contracts;

/**
 * Optional hook allowing host applications to apply banned-word masking or content moderation
 * before bot output is persisted or published.
 */
interface ContentFilterInterface
{
    public function filter(string $text): string;
}
