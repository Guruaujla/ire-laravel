<?php

declare(strict_types=1);

namespace Ezee\IntegrationRuntime\Laravel\Events;

use Ezee\IntegrationRuntime\WebhookEvent;

/**
 * A shipment, or a parcel followed on its own, has a new tracking status
 * (`shipping.tracking.updated`). Delivered only when the webhook endpoint lists
 * the event (it is opt-in).
 *
 * Exactly one of `$shipmentId` and `$trackingNumber` is set. Deliveries can
 * arrive out of order: keep the one with the newest `$event->occurredAt`.
 */
class ShippingTrackingUpdated
{
    final public function __construct(
        public readonly string $tenantId,
        public readonly string $connectionId,
        public readonly ?string $providerKey,
        public readonly ?string $shipmentId,
        public readonly ?string $trackingNumber,
        /** For example `in_transit`, `out_for_delivery`, `delivered` or `exception`. */
        public readonly string $status,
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
            $string('shipment_id'),
            $string('tracking_number'),
            $string('status') ?? 'unknown',
            $event,
        );
    }
}
