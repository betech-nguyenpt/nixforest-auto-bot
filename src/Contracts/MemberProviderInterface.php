<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Contracts;

use DateTimeImmutable;
use Nixforest\AutoBot\Model\MemberInfo;

/**
 * Port implemented by the host application to expose member metadata (birthdays, user lookups).
 */
interface MemberProviderInterface
{
    /**
     * Returns active members whose birthday matches the month/day of $date.
     *
     * @return list<MemberInfo>
     */
    public function getBirthdayMembers(DateTimeImmutable $date): array;

    public function getMemberById(int $userId): ?MemberInfo;
}
