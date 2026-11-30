<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Transport;

use CurlHandle;
use SensitiveParameter;
use Throwable;

/** Fresh HTTP/1.1 connections only. Requires ext-curl, TLS and asynchronous name resolution. */
final readonly class CurlAdapter implements Adapter
{
    private ?string $caFile;

    public function __construct(#[SensitiveParameter] mixed $caFile = null)
    {
        if ($caFile !== null && (!is_string($caFile) || str_contains($caFile, "\0") || !is_readable($caFile))) {
            throw new TransportException(Failure::Configuration);
        }
        $this->caFile = $caFile;
        if (!$this->isQualified()) {
            throw new TransportException(Failure::CurlUnavailable);
        }
    }

    public function isQualified(): bool
    {
        if (!extension_loaded('curl') || !defined('CURLOPT_QUICK_EXIT')) {
            return false;
        }
        $version = curl_version();

        return in_array('https', $version['protocols'], true)
            && ($version['features'] & CURL_VERSION_ASYNCHDNS) !== 0;
    }

    public function send(
        #[SensitiveParameter] Request $request,
        #[SensitiveParameter] BaseUrl $baseUrl,
        #[SensitiveParameter] Invocation $invocation,
    ): Response {
        $handle = curl_init();
        if ($handle === false) {
            throw new TransportException(Failure::Configuration);
        }

        $collector = new ResponseCollector($invocation);
        $options = $this->curlOptions($request, $baseUrl->resolve($request), $invocation, $collector);
        try {
            // Suppress native diagnostics, which may contain URLs, paths or peer-controlled values.
            $configured = @curl_setopt_array($handle, $options);
        } catch (Throwable) {
            $configured = false;
        }
        if (!$configured) {
            throw new TransportException(Failure::Configuration);
        }
        if ($collector->poll() !== 0) {
            throw new TransportException($collector->failure() ?? Failure::Cancelled);
        }
        $remaining = $invocation->remainingMs();
        if ($remaining === 0) {
            throw new TransportException(Failure::Deadline);
        }
        if (
            !curl_setopt($handle, CURLOPT_TIMEOUT_MS, $remaining)
            || !curl_setopt($handle, CURLOPT_CONNECTTIMEOUT_MS, min($remaining, $invocation->options->connectTimeoutMs))
        ) {
            throw new TransportException(Failure::Configuration);
        }
        try {
            $result = @curl_exec($handle);
        } catch (Throwable) {
            throw new TransportException(Failure::Network, true);
        }
        if ($result === false) {
            throw $this->failure($handle, $collector);
        }

        return $collector->finish();
    }

    /** @return array<int, mixed> */
    private function curlOptions(
        #[SensitiveParameter] Request $request,
        #[SensitiveParameter] string $url,
        #[SensitiveParameter] Invocation $invocation,
        #[SensitiveParameter] ResponseCollector $collector,
    ): array {
        $headers = ['Connection: close', 'Expect:', 'Accept-Encoding: ' .
            ($invocation->options->allowGzip ? 'gzip, identity' : 'identity')];
        foreach ($request->headers() as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }
        $body = $request->body();
        if ($body !== null && !isset($request->headers()['content-type'])) {
            $headers[] = 'Content-Type:';
        }

        $options = [
            CURLOPT_URL => $url,
            CURLOPT_PROTOCOLS_STR => 'HTTPS',
            CURLOPT_PATH_AS_IS => true,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
            CURLOPT_SSL_ENABLE_ALPN => false,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_HTTP09_ALLOWED => false,
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_HTTPAUTH => CURLAUTH_NONE,
            CURLOPT_HTTP_CONTENT_DECODING => false,
            CURLOPT_NOSIGNAL => true,
            // A threaded resolver must not delay the caller while it finishes cleanup.
            CURLOPT_QUICK_EXIT => true,
            CURLOPT_NOPROGRESS => false,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_XFERINFOFUNCTION => static fn (): int => $collector->poll(),
            CURLOPT_HEADERFUNCTION => static fn (CurlHandle $curl, #[SensitiveParameter] string $line): int =>
                $collector->header($line),
            CURLOPT_WRITEFUNCTION => static fn (CurlHandle $curl, #[SensitiveParameter] string $bytes): int =>
                $collector->write($bytes),
        ];
        if ($this->caFile !== null) {
            $options[CURLOPT_CAINFO] = $this->caFile;
        }
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        $options[CURLOPT_CUSTOMREQUEST] = $request->method;

        return $options;
    }

    private function failure(CurlHandle $handle, #[SensitiveParameter] ResponseCollector $collector): TransportException
    {
        $error = curl_errno($handle);
        $connection = in_array($error, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT], true);
        $tls = in_array($error, [CURLE_SSL_CACERT, CURLE_SSL_CONNECT_ERROR, CURLE_SSL_CACERT_BADFILE], true);
        $requestBytes = curl_getinfo($handle, CURLINFO_REQUEST_SIZE);
        $possiblyDispatched = $requestBytes !== 0 || !($connection || $tls);
        $reason = $collector->failure() ?? match (true) {
            $error === CURLE_OPERATION_TIMEDOUT => Failure::Deadline,
            $connection => Failure::Connection,
            $tls => Failure::Tls,
            $error === CURLE_PARTIAL_FILE => Failure::Incomplete,
            in_array($error, [CURLE_WEIRD_SERVER_REPLY, CURLE_UNSUPPORTED_PROTOCOL], true) => Failure::Malformed,
            $error === CURLE_RECV_ERROR && $collector->hasStartedResponse() => Failure::Incomplete,
            default => Failure::Network,
        };

        return new TransportException($reason, $possiblyDispatched);
    }
}
