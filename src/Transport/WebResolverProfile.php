<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Transport;

use Throwable;

/** @internal The reviewed in-process resolver profile. */
final class WebResolverProfile
{
    // Alpine 3.24 x86_64: stock ext-curl, libcurl with ordinary c-ares resolution, and c-ares.
    private const LIBRARIES = [
        'curl.so' => '3e32c13b4e1816b78301e0ebfb1db7d742ec4c9c8e9d81d77ba4634fb1e63f7d',
        'libcurl.so.4.8.0' => '1ee394034d4872936a253abf0f3c22f88677f450fe56b810efab2e3820184c04',
        'libcares.so.2.19.8' => 'ea80a8184082a25891b95a4c5c48d08de90eb7a133f9d6484de8c94874168f46',
    ];
    private static ?bool $qualified = null;

    public static function isSupported(): bool
    {
        try {
            return self::$qualified ??= self::qualify();
        } catch (Throwable) {
            return self::$qualified = false;
        }
    }

    private static function qualify(): bool
    {
        if (
            PHP_OS_FAMILY !== 'Linux' || PHP_ZTS || PHP_VERSION_ID !== 80513
            || !extension_loaded('curl')
            || (PHP_SAPI !== 'fpm-fcgi' && (
                PHP_SAPI !== 'apache2handler' || !function_exists('apache_get_modules')
                || !in_array('prefork', apache_get_modules(), true)
            ))
        ) {
            return false;
        }
        $curl = curl_version();
        if (
            $curl['version_number'] !== 0x081700 || ($curl['ares'] ?? null) !== '1.34.9'
            || $curl['host'] !== 'x86_64-alpine-linux-musl'
            || !str_starts_with($curl['ssl_version'], 'OpenSSL/')
        ) {
            return false;
        }

        return self::verifyLoadedLibraries();
    }

    private static function verifyLoadedLibraries(): bool
    {
        // Limit work even when the application loads a very large number of mappings.
        $maps = @file_get_contents('/proc/self/maps', false, null, 0, 262_144);
        if ($maps === false || strlen($maps) === 262_144) {
            return false;
        }
        $pattern = '~^[\da-f]+-[\da-f]+ r-x[ps] [\da-f]+ ([\da-f]+):([\da-f]+) (\d+) +'
            . '(/\S*/(curl\.so|lib(?:curl|cares)\.so\S*))(.*)$~D';
        $seen = [];
        foreach (explode("\n", $maps) as $line) {
            if (!preg_match($pattern, $line, $match)) {
                continue;
            }
            [, $major, $minor, $inode, $path, $name, $suffix] = $match;
            if (
                $suffix !== '' || isset($seen[$name]) || !isset(self::LIBRARIES[$name])
                || !self::matchesMappedFile(
                    $path,
                    (int) $inode,
                    (int) hexdec($major),
                    (int) hexdec($minor),
                    self::LIBRARIES[$name],
                )
            ) {
                return false;
            }
            $seen[$name] = true;
        }

        return count($seen) === count(self::LIBRARIES);
    }

    private static function matchesMappedFile(string $path, int $inode, int $major, int $minor, string $digest): bool
    {
        $file = @fopen($path, 'rb');
        if ($file === false) {
            return false;
        }
        try {
            $stat = fstat($file);
            if ($stat === false || $stat['ino'] !== $inode || $stat['size'] <= 0 || $stat['size'] > 2_097_152) {
                return false;
            }
            // Linux dev_t encoding lets us compare the opened inode with the actual executable mapping.
            $device = $stat['dev'];
            if (
                (($device >> 8 & 0xfff) | ($device >> 32 & ~0xfff)) !== $major
                || (($device & 0xff) | ($device >> 12 & ~0xff)) !== $minor
            ) {
                return false;
            }
            $hash = hash_init('sha256');

            return hash_update_stream($hash, $file, $stat['size']) === $stat['size']
                && hash_final($hash) === $digest;
        } finally {
            fclose($file);
        }
    }
}
