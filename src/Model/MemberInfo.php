<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Model;

use DateTimeImmutable;

/**
 * Represents a member record provided by the host application (for welcome messages, birthdays, etc.).
 */
final readonly class MemberInfo
{
    public function __construct(
        public int $id,
        public string $username,
        public string $fullname,
        public ?string $email = null,
        public ?DateTimeImmutable $birthday = null,
        public ?DateTimeImmutable $joinedAt = null,
    ) {}
}
