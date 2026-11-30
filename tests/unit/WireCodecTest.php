<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use VatEngine\Sdk\Generated\Model\AuthContext;
use VatEngine\Sdk\Generated\Model\CommittedSupplyInput;
use VatEngine\Sdk\Generated\Model\OSSReportExportTotals;
use VatEngine\Sdk\Generated\Model\SmeEligibilityResponse;
use VatEngine\Sdk\Generated\Schema;
use VatEngine\Sdk\Wire\ResponseMode;
use VatEngine\Sdk\Wire\WireCodec;
use VatEngine\Sdk\Wire\WireException;

final class WireCodecTest extends TestCase
{
    /** @return iterable<string, array{mixed}> */
    public static function invalidIntegers(): iterable
    {
        yield 'coerced string' => ['9007199254740993'];
        yield 'integral float' => [1.0];
        yield 'unsafe float' => [9007199254740992.0];
        yield 'boolean' => [true];
        yield 'null' => [null];
        yield 'zero' => [0];
        yield 'negative' => [-1];
    }

    #[DataProvider('invalidIntegers')]
    public function testRejectsInvalidInputInteger(mixed $value): void
    {
        $this->expectException(WireException::class);
        (new WireCodec())->encode($value, self::exportIdSchema());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidTokens(): iterable
    {
        $tokens = [
            '9223372036854775808', '-9223372036854775809', '1e0', '1.0', '01',
            '+1', '"9007199254740993"', 'NaN', 'Infinity',
        ];
        foreach ($tokens as $token) {
            yield $token => [$token];
        }
    }

    #[DataProvider('invalidTokens')]
    public function testRejectsInvalidJsonIntegerToken(string $token): void
    {
        $this->expectException(WireException::class);
        (new WireCodec())->decode($token, self::exportIdSchema());
    }

    public function testSignedSupplyAmountsAndIdentifiersRoundTripExactly(): void
    {
        $exchange = self::fixture('signed-int64-boundaries')['exchanges'][0];
        $input = CommittedSupplyInput::fromWire(json_decode($exchange['request']['body'], flags: JSON_THROW_ON_ERROR));
        self::assertSame('9007199254740993', $input->getSourceProfileId());
        self::assertSame(PHP_INT_MIN, $input->getEvent()->taxable_amount_minor);
        self::assertSame(PHP_INT_MAX, $input->getEvent()->event_version);
        self::assertFalse($input->getEvent()->prices_include_tax);
        $encoded = (new WireCodec())->encode($input->toWire(), 'POST /v1/supplies request');
        self::assertStringContainsString('"taxable_amount_minor":-9223372036854775808', $encoded);
        self::assertStringContainsString('"event_version":9223372036854775807', $encoded);
        $receipt = (new WireCodec())->decode($exchange['response']['body'], 'POST /v1/supplies response 201');
        self::assertInstanceOf(stdClass::class, $receipt);
        self::assertSame('9223372036854775807', $receipt->event_version);
        foreach ([1, 9007199254740993, PHP_INT_MAX] as $id) {
            self::assertSame((string) $id, (new WireCodec())->encode($id, self::exportIdSchema()));
            self::assertSame($id, (new WireCodec())->decode((string) $id, self::exportIdSchema()));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function validUuids(): iterable
    {
        yield 'lowercase' => ['00112233-4455-6677-8899-aabbccddeeff'];
        yield 'mixed case' => ['aaBBccdd-0123-FABC-f123-abcdef123456'];
        yield 'uppercase' => ['AABBCCDD-0123-FABC-F123-ABCDEF123456'];
        yield 'nil' => ['00000000-0000-0000-0000-000000000000'];
        yield 'max' => ['ffffffff-ffff-ffff-ffff-ffffffffffff'];
    }

    #[DataProvider('validUuids')]
    public function testUuidSyntaxPreservesExactInput(string $uuid): void
    {
        $codec = new WireCodec();
        $schema = 'GET /v1/supplies/{id} parameter path:id';
        self::assertSame('"' . $uuid . '"', $codec->encode($uuid, $schema));
        self::assertSame($uuid, $codec->decode('"' . $uuid . '"', $schema));
    }

    /** @return iterable<string, array{string}> */
    public static function malformedUuids(): iterable
    {
        $canonical = '00112233-4455-6677-8899-aabbccddeeff';
        yield 'bad hex' => ['0011223g-4455-6677-8899-aabbccddeeff'];
        yield 'compact' => [str_replace('-', '', $canonical)];
        yield 'extra separator' => [$canonical . '-'];
        yield 'braces' => ['{' . $canonical . '}'];
        yield 'urn' => ['urn:uuid:' . $canonical];
        yield 'newline' => [$canonical . "\n"];
        yield 'empty' => [''];
    }

    #[DataProvider('malformedUuids')]
    public function testMalformedUuidPathParameterIsRejected(string $uuid): void
    {
        $this->expectException(WireException::class);
        $this->expectExceptionMessage('Expected a UUID');
        (new WireCodec())->encode($uuid, 'GET /v1/supplies/{id} parameter path:id');
    }

    public function testCorrectionReferenceRetainsCaseAndRejectsMalformedIdentifier(): void
    {
        $body = self::fixture('signed-int64-boundaries')['exchanges'][0]['request']['body'];
        $wire = json_decode($body, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $wire);
        $reference = 'AA112233-4455-6677-8899-aabbccddeeff';
        $wire->original_supply_event_id = $reference;
        $model = CommittedSupplyInput::fromWire($wire);
        self::assertTrue($model->has('original_supply_event_id'));
        self::assertSame($reference, $model->getOriginalSupplyEventId());
        $wire->original_supply_event_id = 'bad-original-sale-id';
        $this->expectException(WireException::class);
        $this->expectExceptionMessage('Expected a UUID');
        CommittedSupplyInput::fromWire($wire);
    }

    public function testMalformedCommittedSupplyReceiptUuidIsRejectedOnDecode(): void
    {
        $receipt = self::fixture('supply-replay')['exchanges'][0]['response']['body'];
        $invalid = str_replace('00000000-0000-4000-8000-000000000002', 'bad-supply-id', $receipt);
        $this->expectException(WireException::class);
        $this->expectExceptionMessage('Expected a UUID');
        (new WireCodec())->decode($invalid, 'POST /v1/supplies response 201');
    }

    public function testMalformedAgentRegistrationAccountUuidIsRejectedOnEncode(): void
    {
        $body = self::fixture('agent-registration')['exchanges'][0]['request']['body'];
        $wire = json_decode($body, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $wire);
        $wire->account_id = 'bad-account-id';
        $this->expectException(WireException::class);
        $this->expectExceptionMessage('Expected a UUID');
        (new WireCodec())->encode($wire, 'POST /agent/auth request');
    }

    public function testNullableAndOmittedUuidStatesArePreserved(): void
    {
        $codec = new WireCodec();
        $wire = $codec->decode('{"items":[],"next_cursor":null}', 'GET /v1/supplies response 200');
        self::assertInstanceOf(stdClass::class, $wire);
        self::assertTrue(property_exists($wire, 'next_cursor'));
        self::assertNull($wire->next_cursor);
        self::assertSame(
            '{"items":[],"next_cursor":null}',
            $codec->encode($wire, 'GET /v1/supplies response 200'),
        );
        $sale = CommittedSupplyInput::fromJson(self::fixture('supply-replay')['exchanges'][0]['request']['body']);
        self::assertFalse($sale->has('original_supply_event_id'));
        self::assertNull($sale->getOriginalSupplyEventId());
    }

    public function testOptionalAndNullableValuesAndDoubleAreDistinct(): void
    {
        $fixture = self::fixture('sme-decimal-null-and-omission');
        foreach ($fixture['exchanges'] as $exchange) {
            $raw = $exchange['response']['body'];
            $expected = json_decode($raw, flags: JSON_THROW_ON_ERROR);
            self::assertInstanceOf(stdClass::class, $expected);
            $dto = SmeEligibilityResponse::fromJson($raw);
            self::assertSame($expected->annual_turnover_nac, $dto->getAnnualTurnoverNac());
            self::assertSame(property_exists($expected, 'ecb_rate_eur'), $dto->has('ecb_rate_eur'));
            self::assertSame($expected->ecb_rate_eur ?? null, $dto->getEcbRateEur());
            self::assertSame($expected->eligible_for_exemption, $dto->getEligibleForExemption());
        }
        $dto = SmeEligibilityResponse::fromJson($fixture['exchanges'][0]['response']['body']);
        $object = $dto->toWire();
        self::assertInstanceOf(stdClass::class, $object);
        $object->policy->one_national_annual_threshold = 'modified';
        self::assertNotSame('modified', $dto->getPolicy()->one_national_annual_threshold);
    }

    public function testMonetaryStringsRetainScaleAndMagnitude(): void
    {
        $money = (object) [
            'taxable_amount' => '9007199254740993.00',
            'current_vat_amount' => '20.00',
            'correction_vat_amount' => '-2.00',
            'vat_amount' => '18.00',
        ];
        $dto = OSSReportExportTotals::fromWire($money);
        self::assertSame('9007199254740993.00', $dto->getTaxableAmount());
        self::assertSame('-2.00', $dto->getCorrectionVatAmount());
        $encoded = (new WireCodec())->encode($dto->toWire(), 'OSSReportExportTotals');
        self::assertStringContainsString('"vat_amount":"18.00"', $encoded);
        $money->taxable_amount = 1.0;
        $this->expectException(WireException::class);
        OSSReportExportTotals::fromWire($money);
    }

    public function testNullableDoubleRoundTripsEvenWhenApplicationUsesLowSerializePrecision(): void
    {
        $codec = new WireCodec();
        $schema = 'SmeEligibilityResponse';
        $body = self::fixture('sme-decimal-null-and-omission')['exchanges'][1]['response']['body'];
        $wire = $codec->decode($body, $schema);
        self::assertInstanceOf(stdClass::class, $wire);
        $before = ini_set('serialize_precision', '2');
        self::assertIsString($before);
        try {
            $encoded = $codec->encode($wire, $schema);
            self::assertSame(4.275, SmeEligibilityResponse::fromJson($encoded)->getEcbRateEur());
            self::assertSame('2', ini_get('serialize_precision'));
        } finally {
            ini_set('serialize_precision', $before);
        }
    }

    public function testShapeDistinguishesListsAndObjects(): void
    {
        $input = self::fixture('auth-context-discovery')['exchanges'][0]['response']['body'];
        self::assertSame(['calculate-only'], AuthContext::fromJson($input)->getScopes());
        $this->expectException(WireException::class);
        AuthContext::fromJson(str_replace('["calculate-only"]', '{"0":"calculate-only"}', $input));
    }

    public function testUnknownAdditiveFieldsAreNotExposed(): void
    {
        $raw = self::fixture('auth-context-discovery')['exchanges'][0]['response']['body'];
        $changed = substr($raw, 0, -1) . ',"future":{"unbounded_numeric_domain":1e999,"a":[1,2]}}';
        $dto = AuthContext::fromJson($changed);
        self::assertFalse($dto->has('future'));
        self::assertSame('sandbox', $dto->getEnvironment());
    }

    public function testFutureEnumsAreOpaqueOnlyInExplicitInformationalMode(): void
    {
        $raw = self::fixture('sme-decimal-null-and-omission')['exchanges'][0]['response']['body'];
        $changed = str_replace('"indeterminate"', '"future_outcome"', $raw);
        $compatible = SmeEligibilityResponse::fromJson($changed, mode: ResponseMode::Informational);
        self::assertSame('future_outcome', $compatible->getEligibilityStatus());
        $this->expectException(WireException::class);
        SmeEligibilityResponse::fromJson($changed);
    }

    /** @return iterable<string, array{string, int, int}> */
    public static function invalidJsonDocuments(): iterable
    {
        yield 'escaped duplicate' => ['{"environment":1,"environmen\u0074":2}', 1024, 64];
        yield 'duplicate in skipped child' => ['{"unknown":[{"a":1,"a":2}]}', 1024, 64];
        yield 'malformed UTF-8' => ["{\"value\":\"\xC3\x28\"}", 1024, 64];
        yield 'size limit' => ['{"value":"abcdef"}', 6, 64];
        yield 'depth limit' => ['{"value":[{"a":0}]}', 1024, 2];
    }

    #[DataProvider('invalidJsonDocuments')]
    public function testMalformedOrOversizedDocumentsFailBeforeSchemaValidation(
        string $raw,
        int $maxBytes,
        int $maxDepth,
    ): void {
        $this->expectException(WireException::class);
        $this->expectExceptionMessageMatches('/^(Duplicate JSON|Invalid JSON|Expected a JSON string within)/');
        (new WireCodec($maxBytes, $maxDepth))->decode($raw, 'AuthContext');
    }

    public function testBoundsApplyOnWriteEvenToAnUnknownField(): void
    {
        $this->expectExceptionMessage('JSON byte limit exceeded');
        (new WireCodec(32))->encode((object) ['future' => str_repeat('x', 64)], 'AuthContext');
    }

    public function testEncodeRejectsCyclicInputBeforeSerializing(): void
    {
        $value = new stdClass();
        $value->cycle = $value;
        $this->expectExceptionMessage('JSON depth limit exceeded');
        (new WireCodec(maxDepth: 3))->encode($value, 'AuthContext');
    }

    public function testWeakPhpCallerCannotCoerceWireInputs(): void
    {
        $weakCall = require __DIR__ . '/weak-call.php';
        self::assertSame(4, $weakCall());
    }

    public function testRepeatedSchemaGenerationUsesAcceptedDigest(): void
    {
        $manifest = file_get_contents(__DIR__ . '/../../contract/manifest.json');
        self::assertIsString($manifest);
        $parsed = json_decode($manifest, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($parsed['artifact']['sha256'], Schema::OPENAPI_SHA256);
    }

    public function testAllSharedJsonExchangesMatchGeneratedWireShapes(): void
    {
        $codec = new WireCodec();
        $bodyCount = 0;
        foreach (self::cases() as $case) {
            foreach ($case['exchanges'] as $exchange) {
                foreach (['request', 'response'] as $side) {
                    $message = $exchange[$side];
                    if (($message['media'] ?? null) !== 'application/json' || !isset($message['body'])) {
                        continue;
                    }
                    $schema = $case['operation'] . ' ' . $side;
                    if ($side === 'response') {
                        $schema .= ' ' . $message['status'];
                    }
                    try {
                        $codec->decode($message['body'], $schema);
                        self::assertArrayNotHasKey('schemaError', $message, $case['id'] . ' ' . $schema);
                    } catch (WireException $error) {
                        self::assertArrayHasKey(
                            'schemaError',
                            $message,
                            $case['id'] . ' ' . $schema . ' ' . $error->getMessage(),
                        );
                    }
                    ++$bodyCount;
                }
            }
        }
        self::assertSame(55, $bodyCount);
    }

    /** @return list<array<string, mixed>> */
    private static function cases(): array
    {
        $raw = file_get_contents(__DIR__ . '/../../contract/fixtures/cases.json');
        self::assertIsString($raw);
        return json_decode($raw, true, flags: JSON_THROW_ON_ERROR)['cases'];
    }

    /** @return array<string, mixed> */
    private static function fixture(string $id): array
    {
        foreach (self::cases() as $case) {
            if ($case['id'] === $id) {
                return $case;
            }
        }
        throw new \LogicException('Expected a reviewed fixture.');
    }

    private static function exportIdSchema(): string
    {
        return 'GET /v1/reports/locked-return-periods/union-oss/exports/{exportID} parameter path:exportID';
    }
}
