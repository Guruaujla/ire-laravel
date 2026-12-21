<?php

declare(strict_types=1);

namespace Ezee\IntegrationRuntime\Laravel\Events;

use Ezee\IntegrationRuntime\WebhookEvent;

/**
 * A connection's provider health changed (`connection.health_changed`).
 * Delivered only when the webhook endpoint lists the event (it is opt-in).
 *
 * `health` is `failing` (calls to the provider keep failing and the runtime
 * paused them for this connection) or `recovered` (a real call succeeded
 * again). One event per change, never one per failed call; any provider,
 * PBX included. It is driven by real calls: a connection nobody calls sends
 * nothing. Order is not guaranteed: keep the event with the newest
 * `occurredAt` per connection. The delivery can repeat.
 */
class ConnectionHealthChanged
{
    final public function __construct(
        public readonly string $tenantId,
        public readonly string $connectionId,
        public readonly ?string $providerKey,
        public readonly ?string $health,
        public readonly ?string $lastErrorCode,
        public readonly string $occurredAt,
        public readonly WebhookEvent $event,
    ) {}

    /**
     * @internal Built by the webhook controller from a verified delivery.
     *
     * Reads `data.connection` from the verified body, so it works with every
     * SDK version that accepts the event type.
     */
    public static function fromWebhook(WebhookEvent $event): static
    {
        $data = $event->payload['data'] ?? null;
        $connection = is_array($data) && is_array($data['connection'] ?? null) ? $data['connection'] : [];
        $string = static fn(string $key): ?string => isset($connection[$key]) && is_string($connection[$key]) ? $connection[$key] : null;

        return new static(
            $event->tenantId,
            $string('id') ?? '',
            $string('provider_key'),
            $string('health'),
            $string('last_error_code'),
            $event->occurredAt,
            $event,
        );
    }

    public function isFailing(): bool
    {
        return $this->health === 'failing';
    }

    public function isRecovered(): bool
    {
        return $this->health === 'recovered';
    }
}
