<?php

declare(strict_types=1);

namespace Ezee\IntegrationRuntime\Laravel\Events;

use Ezee\IntegrationRuntime\WebhookEvent;

/**
 * A customer was added in the accounting system (`context.record.created`):
 * a phone or email that matched nobody may match now, so look it up again
 * with `IntegrationRuntime::context()->lookup()`. Delivered only when the
 * webhook endpoint lists the event (it is opt-in).
 *
 * It carries no customer data. More than 100 new customers at once arrive as
 * one `context.index.ready` ({@see ContextIndexReady}) instead: list both.
 */
class ContextRecordCreated
{
    final public function __construct(
        public readonly string $tenantId,
        public readonly string $connectionId,
        public readonly ?string $providerKey,
        public readonly ?string $providerAccountId,
        public readonly ?string $category,
        public readonly ?string $recordType,
        public readonly string $providerRef,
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
            $string('record_type'),
            $string('provider_ref') ?? '',
            $event,
        );
    }
}
