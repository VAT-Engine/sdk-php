<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Transport;

enum Failure: string
{
    case CurlUnavailable = 'curl_unavailable';
    case UnsupportedWebProfile = 'unsupported_web_profile';
    case Configuration = 'invalid_configuration';
    case Request = 'invalid_request';
    case Cancelled = 'cancelled';
    case Deadline = 'deadline_exceeded';
    case Connection = 'connection_failed';
    case Tls = 'tls_verification_failed';
    case Network = 'network_failed';
    case Adapter = 'adapter_failed';
    case Redirect = 'redirect_rejected';
    case Malformed = 'malformed_response';
    case Incomplete = 'incomplete_response';
    case HeaderLimit = 'response_header_limit';
    case BodyLimit = 'response_body_limit';
    case Encoding = 'unsupported_response_encoding';
}
