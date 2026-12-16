<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Contracts;

use Nixforest\AutoBot\Model\PublishResult;

/**
 * Port implemented by the host framework (Yii3, Yii2, Laravel) to publish threads and replies.
 */
interface PublisherInterface
{
    /**
     * Publishes a new top-level post/thread in the target channel.
     *
     * @param array<string, mixed> $context
     */
    public function publishThread(
        int $channelId,
        int $authorUserId,
        string $title,
        string $content,
        array $context = [],
    ): PublishResult;

    /**
     * Publishes a reply/comment on an existing thread.
     *
     * @param array<string, mixed> $context
     */
    public function publishReply(
        int $channelId,
        int $threadId,
        int $authorUserId,
        string $content,
        array $context = [],
    ): PublishResult;
}
