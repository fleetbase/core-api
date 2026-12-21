<?php

namespace Fleetbase\Carriers;

use Illuminate\Support\Carbon;

/** One way a carrier would take the shipment, and what it costs. */
final class Rate
{
    /**
     * @param string               $service     the carrier's code for it; it comes back in `book()`
     * @param string               $serviceName as people read it: "Express Worldwide", "Van"
     * @param int                  $amount      in minor units of `currency` (1240 is 12.40; a currency without decimals is whole)
     * @param string               $currency    the one the carrier charges in, ISO 4217
     * @param ?string              $id          the carrier's own id for this quotation, when it has one
     * @param ?Carbon              $arrivesAt   when it would be there
     * @param ?int                 $transitDays when only that is known
     * @param ?Carbon              $expiresAt   a quotation that is only good until then; Fleetbase does not book it afterwards
     * @param array<string, mixed> $meta        whatever `book()` needs to find this quotation again. It stays on the server.
     */
    public function __construct(
        public readonly string $service,
        public readonly string $serviceName,
        public readonly int $amount,
        public readonly string $currency,
        public readonly ?string $id = null,
        public readonly ?Carbon $arrivesAt = null,
        public readonly ?int $transitDays = null,
        public readonly bool $isTracked = true,
        public readonly ?Carbon $expiresAt = null,
        public readonly ?string $note = null,
        public readonly array $meta = [],
    ) {
    }

    public function toArray(): array
    {
        return ['service' => $this->service, 'service_name' => $this->serviceName, 'amount' => $this->amount, 'currency' => strtoupper($this->currency), 'id' => $this->id, 'arrives_at' => $this->arrivesAt?->toIso8601String(), 'transit_days' => $this->transitDays, 'is_tracked' => $this->isTracked, 'expires_at' => $this->expiresAt?->toIso8601String(), 'note' => $this->note, 'meta' => $this->meta];
    }

    public static function fromArray(array $from): self
    {
        $at = fn (string $key) => empty($from[$key]) ? null : Carbon::parse($from[$key]);

        return new self((string) $from['service'], (string) ($from['service_name'] ?? $from['service']), (int) $from['amount'], (string) $from['currency'], $from['id'] ?? null, $at('arrives_at'), isset($from['transit_days']) ? (int) $from['transit_days'] : null, (bool) ($from['is_tracked'] ?? true), $at('expires_at'), $from['note'] ?? null, (array) ($from['meta'] ?? []));
    }
}
