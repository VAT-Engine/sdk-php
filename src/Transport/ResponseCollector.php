<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Transport;

use SensitiveParameter;

/** @internal HTTP/1.x framing and streaming limits for the reference adapter. */
final class ResponseCollector
{
    private int $headerBytes = 0;
    private ?int $status = null;
    /** @var array<string, list<string>> */
    private array $headers = [];
    private bool $headersComplete = false;
    private ?int $length = null;
    private bool $gzip = false;
    private string $body = '';
    private ?Failure $failure = null;

    public function __construct(#[SensitiveParameter] private readonly Invocation $invocation)
    {
    }

    public function poll(): int
    {
        $this->failure ??= $this->invocation->abortReason();

        return $this->failure === null ? 0 : 1;
    }

    public function failure(): ?Failure
    {
        return $this->failure;
    }

    public function hasStartedResponse(): bool
    {
        return $this->status !== null || $this->headerBytes !== 0;
    }

    public function header(#[SensitiveParameter] string $line): int
    {
        if ($this->poll() !== 0) {
            return 0;
        }
        $bytes = strlen($line);
        $this->headerBytes += $bytes;
        if ($this->headerBytes > $this->invocation->options->maxHeaderBytes) {
            return $this->abort(Failure::HeaderLimit);
        }
        if ($this->status === null) {
            if (!preg_match('/\AHTTP\/1\.[01] ([1-5][0-9]{2})(?: [^\x00-\x1f\x7f]*)?\r\n\z/D', $line, $match)) {
                return $this->abort(Failure::Malformed);
            }
            $this->status = (int) $match[1];

            return $bytes;
        }
        if ($line === "\r\n") {
            if ($this->headersComplete) {
                return $bytes;
            }
            if ($this->status < 200 && $this->status !== 101) {
                $this->status = null;
                $this->headers = [];

                return $bytes;
            }
            $failure = $this->validateFraming();
            if ($failure !== null) {
                return $this->abort($failure);
            }
            $this->headersComplete = true;

            return $bytes;
        }
        if (!preg_match('/\A([!#$%&\x27*+.^_`|~0-9A-Za-z-]+):([\t\x20-\x7e\x80-\xff]*)\r\n\z/D', $line, $match)) {
            return $this->abort(Failure::Malformed);
        }

        // Trailers share the byte limit but cannot override response metadata or framing.
        if (!$this->headersComplete) {
            $this->headers[strtolower($match[1])][] = trim($match[2], " \t");
        }

        return $bytes;
    }

    public function write(#[SensitiveParameter] string $bytes): int
    {
        if ($this->poll() !== 0) {
            return 0;
        }
        $length = strlen($this->body) + strlen($bytes);
        if (!$this->headersComplete || ($this->length !== null && $length > $this->length)) {
            return $this->abort(Failure::Malformed);
        }
        if ($length > $this->invocation->options->maxResponseBytes) {
            return $this->abort(Failure::BodyLimit);
        }
        $this->body .= $bytes;

        return strlen($bytes);
    }

    public function finish(): Response
    {
        $this->poll();
        if ($this->failure !== null) {
            throw new TransportException($this->failure, true);
        }
        if (
            $this->status === null || !$this->headersComplete
            || ($this->length !== null && $this->length !== strlen($this->body))
        ) {
            throw new TransportException(Failure::Incomplete, true);
        }

        return new Response($this->status, $this->headers, $this->gzip ? $this->decodeGzip() : $this->body);
    }

    /** @return array{} */
    public function __debugInfo(): array
    {
        return [];
    }

    private function abort(Failure $failure): int
    {
        $this->failure = $failure;

        return 0;
    }

    private function validateFraming(): ?Failure
    {
        if ($this->status === 101) {
            return Failure::Malformed;
        }
        if ($this->status >= 300 && $this->status < 400 && $this->status !== 304) {
            return Failure::Redirect;
        }
        $length = $this->headers['content-length'] ?? [];
        $transfer = array_map('strtolower', $this->headers['transfer-encoding'] ?? []);
        $bodyless = in_array($this->status, [204, 304], true);
        if (
            count($length) > 1 || ($length !== [] && !preg_match('/\A[0-9]+\z/D', $length[0]))
            || ($transfer !== [] && ($transfer !== ['chunked'] || $length !== [] || $bodyless))
            || ($this->status === 204 && $length !== [])
        ) {
            return Failure::Malformed;
        }
        if (!$bodyless && $length === [] && $transfer === []) {
            // A disconnect cannot be distinguished from a complete close-delimited body.
            return Failure::Incomplete;
        }
        $this->length = $bodyless ? 0 : (isset($length[0]) ? (int) $length[0] : null);
        if ($this->length !== null && $this->length > $this->invocation->options->maxResponseBytes) {
            return Failure::BodyLimit;
        }

        $encoding = array_map('strtolower', $this->headers['content-encoding'] ?? []);
        if ($bodyless || $encoding === [] || $encoding === ['identity']) {
            return null;
        }
        $this->gzip = $this->invocation->options->allowGzip && $encoding === ['gzip'];

        return $this->gzip ? null : Failure::Encoding;
    }

    private function decodeGzip(): string
    {
        $context = inflate_init(ZLIB_ENCODING_GZIP);
        if ($context === false) {
            throw new TransportException(Failure::Encoding, true);
        }
        $decoded = '';
        $length = strlen($this->body);
        // Bound native output from each call as well as cumulative encoded and decoded bytes.
        for ($offset = 0; $offset < $length; $offset += 256) {
            $abort = $this->invocation->abortReason();
            if ($abort !== null) {
                throw new TransportException($abort, true);
            }
            $chunk = @inflate_add($context, substr($this->body, $offset, 256), ZLIB_SYNC_FLUSH);
            if ($chunk === false) {
                throw new TransportException(Failure::Malformed, true);
            }
            if (strlen($decoded) + strlen($chunk) > $this->invocation->options->maxResponseBytes) {
                throw new TransportException(Failure::BodyLimit, true);
            }
            $decoded .= $chunk;
            if (inflate_get_status($context) === ZLIB_STREAM_END) {
                if (inflate_get_read_len($context) !== $length) {
                    throw new TransportException(Failure::Encoding, true);
                }

                return $decoded;
            }
        }

        throw new TransportException(Failure::Incomplete, true);
    }
}
