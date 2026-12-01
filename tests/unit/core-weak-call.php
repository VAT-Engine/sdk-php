<?php

use VatEngine\Sdk\VatClient;

// This consumer intentionally omits strict_types.
return static function (VatClient $client, mixed $invalid): void {
    // The test deliberately passes types excluded by the public PHPDoc.
    $client->reports()->downloadLockedUnionOssExport($invalid);
};
