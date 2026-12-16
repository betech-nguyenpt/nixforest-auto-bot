<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Model;

/**
 * Result returned by PublisherInterface when publishing a thread or reply.
 */
final readonly class PublishResult
{
    public function __construct(
        public bool $success,
        public ?int $postId = null,
        public ?string $url = null,
        public ?string $error = null,
    ) {}

    public static function ok(int $postId, ?string $url = null): self
    {
        return new self(true, $postId, $url, null);
    }

    public static function fail(string $error): self
    {
        return new self(false, null, null, $error);
    }
}
