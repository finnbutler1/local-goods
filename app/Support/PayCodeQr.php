<?php

namespace App\Support;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;

/**
 * A pay code as a QR picture for the shop to scan (ADR 0059): "LG:" and the
 * same 6 characters. Not a web address, so another scanner app opens nothing
 * and no address with a code can reach our logs. Drawn here, on the page
 * itself: never a separate image file with an address of its own.
 */
final class PayCodeQr
{
    /** resources/js/counter.js reads only this. */
    public const PREFIX = 'LG:';

    /** Empty squares around it, which scanners need. */
    private const QUIET = 4;

    private function __construct(public readonly int $size, public readonly string $path) {}

    public static function of(string $code): self
    {
        $matrix = Encoder::encode(self::PREFIX.str_replace(' ', '', $code), ErrorCorrectionLevel::M(), 'UTF-8', null, false)->getMatrix();
        $path = '';
        for ($y = 0; $y < $matrix->getHeight(); $y++) {
            for ($x = 0; $x < $matrix->getWidth(); $x++) {
                if ($matrix->get($x, $y) === 1) {
                    $path .= 'M'.($x + self::QUIET).' '.($y + self::QUIET).'h1v1h-1z';
                }
            }
        }

        return new self($matrix->getWidth() + 2 * self::QUIET, $path);
    }
}
