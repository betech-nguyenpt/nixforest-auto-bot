<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Config;

use Cron\CronExpression;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

use function array_values;
use function is_array;
use function trim;

/**
 * Defines when a bot rule should be triggered (cron schedule, domain event, or content queue).
 */
final readonly class TriggerConfig
{
    public const TYPE_CRON = 'cron';
    public const TYPE_EVENT = 'event';
    public const TYPE_QUEUE = 'queue';

    /**
     * @param string $type Trigger type: 'cron', 'event', or 'queue'.
     * @param string|null $cronExpression Standard 5-field cron expression when type is 'cron' or 'queue'.
     * @param string|null $eventName Event name (e.g. 'member.joined', 'mention.received', 'keyword.matched').
     * @param list<string> $keywords Optional keyword triggers for auto-reply matching.
     * @param string $timezone IANA timezone used when evaluating cron expressions.
     */
    public function __construct(
        public string $type = self::TYPE_CRON,
        public ?string $cronExpression = null,
        public ?string $eventName = null,
        public array $keywords = [],
        public string $timezone = 'UTC',
    ) {}

    public function isDue(DateTimeImmutable $now): bool
    {
        if ($this->type !== self::TYPE_CRON && $this->type !== self::TYPE_QUEUE) {
            return false;
        }

        $expr = trim((string) $this->cronExpression);
        if ($expr === '') {
            return false;
        }

        try {
            $tz = new DateTimeZone($this->timezone !== '' ? $this->timezone : 'UTC');
            $localNow = $now->setTimezone($tz);
            return (new CronExpression($expr))->isDue($localNow);
        } catch (Throwable) {
            return false;
        }
    }

    public function matchesEvent(string $eventName): bool
    {
        return $this->type === self::TYPE_EVENT && $this->eventName === $eventName;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $keywords = [];
        if (isset($data['keywords']) && is_array($data['keywords'])) {
            foreach ($data['keywords'] as $kw) {
                $val = trim((string) $kw);
                if ($val !== '') {
                    $keywords[] = $val;
                }
            }
        }

        return new self(
            type: (string) ($data['type'] ?? self::TYPE_CRON),
            cronExpression: isset($data['cron_expression']) ? (string) $data['cron_expression'] : (isset($data['cronExpression']) ? (string) $data['cronExpression'] : null),
            eventName: isset($data['event_name']) ? (string) $data['event_name'] : (isset($data['eventName']) ? (string) $data['eventName'] : null),
            keywords: array_values($keywords),
            timezone: (string) ($data['timezone'] ?? 'UTC'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'cron_expression' => $this->cronExpression,
            'event_name' => $this->eventName,
            'keywords' => $this->keywords,
            'timezone' => $this->timezone,
        ];
    }
}
