<?php

use VatEngine\Sdk\Generated\Model\AuthContextID;
use VatEngine\Sdk\Wire\WireCodec;
use VatEngine\Sdk\Wire\WireException;

// The calls in this file intentionally use PHP's default weak scalar typing.
return static function (): int {
    $rejections = 0;
    $exportId = 'GET /v1/reports/locked-return-periods/union-oss/exports/{exportID} parameter path:exportID';
    $calls = [
        static fn () => new WireCodec('1024'),
        static fn () => AuthContextID::fromWire(1234),
        static fn () => (new WireCodec())->decode(1, 'AuthContextID'),
        static fn () => (new WireCodec())->encode('1', $exportId),
    ];
    foreach ($calls as $call) {
        try {
            $call();
        } catch (WireException) {
            ++$rejections;
        }
    }
    return $rejections;
};
