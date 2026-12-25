<?php

declare(strict_types=1);

namespace Ezee\IntegrationRuntime\Laravel\Events;

use Ezee\IntegrationRuntime\WebhookEvent;

/**
 * Something happened to a shipment (`shipping.shipment.*`). Delivered only when
 * the webhook endpoint lists the event (each one is opt-in).
 *
 * `$change` is the last part of the event type: `created`, `failed`,
 * `uncertain`, `voided`, `void_uncertain`, `void_failed` or `duplicate_found`,
 * and new ones may come. Read the shipment for its state now:
 * `IntegrationRuntime::shipping()->shipment($tenantId, $shipmentId)`.
 */
class ShippingShipmentChanged
{
    final public function __construct(
        public readonly string $tenantId,
        public readonly string $connectionId,
        public readonly ?string $providerKey,
        public readonly string $shipmentId,
        public readonly string $change,
        /** Why, for `failed`, `uncertain`, `void_failed` and `void_uncertain`. */
        public readonly ?string $errorCode,
        /** For `duplicate_found`: the shipment you created in this one's place. */
        public readonly ?string $retryShipmentId,
        public readonly WebhookEvent $event,
    ) {}

    /** Whether the carrier's answer was lost: do not create the shipment again blindly. */
    public function isUncertain(): bool
    {
        return $this->change === 'uncertain';
    }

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
            $string('shipment_id') ?? '',
            substr($event->eventType, strlen('shipping.shipment.')),
            $string('error_code'),
            $string('retry_shipment_id'),
            $event,
        );
    }
}
