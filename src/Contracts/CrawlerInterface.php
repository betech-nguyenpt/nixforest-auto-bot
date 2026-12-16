<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Contracts;

use Nixforest\AutoBot\Config\GuardrailConfig;
use Nixforest\AutoBot\Config\SourceConfig;
use Nixforest\AutoBot\Model\CrawledItem;

/**
 * Port implemented by crawlers (RSS, Web HTML, Facebook Graph API).
 */
interface CrawlerInterface
{
    public function supports(string $sourceType): bool;

    /**
     * @return list<CrawledItem>
     */
    public function fetch(SourceConfig $source, GuardrailConfig $guardrails): array;
}
