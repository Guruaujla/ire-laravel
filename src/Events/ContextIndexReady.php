<?php

declare(strict_types=1);

namespace Ezee\IntegrationRuntime\Laravel\Events;

use Ezee\IntegrationRuntime\WebhookEvent;

/**
 * A connection's customer index finished building (`context.index.ready`):
 * `IntegrationRuntime::context()->lookup()` now answers for it. Delivered only
 * when the webhook endpoint lists the event (it is opt-in).
 *
 * One event per build, so a rebuild sends a new one. It carries counts only,
 * never customer data. The delivery can repeat.
 */
class ContextIndexReady
{
    final public function __construct(
        public readonly string $tenantId,
        public readonly string $connectionId,
        public readonly ?string $providerKey,
        public readonly ?string $providerAccountId,
        public readonly ?string $category,
        public readonly ?int $recordCount,
        public readonly ?string $builtAt,
        public readonly WebhookEvent $event,
    ) {}

    /**
     * @internal Built by the webhook controller from a verified delivery.
     *
     * Reads `data` from the verified body, so it works with every SDK version
     * that accepts the event type.
     */
    public static function fromWebhook(WebhookEvent $event): static
    {
        $data = $event->payload['data'] ?? null;
        $data = is_array($data) ? $data : [];
        $string = static fn(string $key): ?string => isset($data[$key]) && is_string($data[$key]) ? $data[$key] : null;

        return new static(
            $event->tenantId,
            $string('connection_id') ?? '',
            $string('provider_key'),
            $string('provider_account_id'),
            $string('category'),
            is_int($data['record_count'] ?? null) ? $data['record_count'] : null,
            $string('built_at'),
            $event,
        );
    }
}
