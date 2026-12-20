<?php

namespace Fleetbase\Carriers;

/**
 * A paper of a booking: the label of a parcel, or a customs invoice, a manifest. Give its `content` as the carrier
 * sent it (the bytes of the PDF or the image, the text of the ZPL), or the `url` it is kept at. Fleetbase keeps
 * the content itself, so the label is there when the carrier's link has gone.
 */
final class Label
{
    public const PDF = 'pdf';
    public const ZPL = 'zpl';
    public const PNG = 'png';

    public const LABEL    = 'label';
    public const CUSTOMS  = 'customs';
    public const MANIFEST = 'manifest';
    /** A signed proof of delivery, which a carrier has once it is there: give it in `Tracking::$documents`. */
    public const PROOF    = 'proof';
    /** A copy of the waybill for the sender's own files. */
    public const WAYBILL  = 'waybill';

    public const KINDS = [self::LABEL, self::CUSTOMS, self::MANIFEST, self::PROOF, self::WAYBILL];

    /**
     * @param ?string $parcel         the `reference` of the parcel it is for; null: the whole booking
     * @param ?string $trackingNumber of that parcel
     * @param ?string $content        raw, not base64
     */
    public function __construct(
        public readonly string $format = self::PDF,
        public readonly ?string $content = null,
        public readonly ?string $url = null,
        public readonly ?string $parcel = null,
        public readonly ?string $trackingNumber = null,
        public readonly string $kind = self::LABEL,
    ) {
        if ($content === null && $url === null) {
            throw new \InvalidArgumentException('A label has its content or an address it is kept at.');
        }
    }
}
