<?php

declare(strict_types=1);

namespace Ezee\IntegrationRuntime\Laravel\Events;

use Ezee\IntegrationRuntime\WebhookEvent;

/**
 * The runtime passes over a connected mailbox again (`email.sync.reset`,
 * `$lost` false), or could not read it for an hour and announces nothing for
 * now (`email.sync.lost`, `$lost` true). Arrivals and changes since
 * `$lastGoodAt` are announced, removals not: compare your list, read states too, with the Inbox
 * once its `sync.state` is `live`. Delivered only when the webhook endpoint
 * lists the event (it is opt-in).
 */
class EmailSyncInterrupted
{
    final public function __construct(
        public readonly string $tenantId,
        public readonly string $connectionId,
        public readonly bool $lost,
        public readonly ?string $lastGoodAt,
        public readonly ?string $providerKey,
        public readonly ?string $providerAccountId,
        public readonly WebhookEvent $event,
    ) {}

    /**
     * @internal Built by the webhook controller from a verified delivery.
     */
    public static function fromWebhook(WebhookEvent $event): static
    {
        $data = $event->payload['data'] ?? null;
        $data = is_array($data) ? $data : [];
        $string = static fn(string $key): ?string => isset($data[$key]) && is_string($data[$key]) ? $data[$key] : null;

        return new static(
            $event->tenantId,
            $string('connection_id') ?? '',
            $event->eventType === 'email.sync.lost',
            $string('last_good_at'),
            $string('provider_key'),
            $string('provider_account_id'),
            $event,
        );
    }
}
