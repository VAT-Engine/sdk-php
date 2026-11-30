<?php

declare(strict_types=1);

namespace VatEngine\Sdk\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;
use VatEngine\Sdk\Generated\Model\CustomerOSSDeclarations;
use VatEngine\Sdk\Generated\Model\CustomerUnionOSSSummary;
use VatEngine\Sdk\Generated\Model\CustomerVATInformationClassification;
use VatEngine\Sdk\Generated\Model\CustomerVATInformationSource;
use VatEngine\Sdk\Generated\Schema;
use VatEngine\Sdk\Wire\Model;
use VatEngine\Sdk\Wire\WireException;

final class NullableModelTest extends TestCase
{
    /** @return iterable<string, array{class-string<Model>, array<string, mixed>}> */
    public static function nullableComponents(): iterable
    {
        yield 'CustomerVATInformationClassification' => [CustomerVATInformationClassification::class, [
            'version' => 'synthetic',
            'root_digest' => str_repeat('a', 64),
            'node_digest' => str_repeat('b', 64),
            'display_code' => '01',
            'description' => 'Synthetic classification',
            'valid_from' => '2026-01-01',
            'valid_to' => null,
            'source_reference' => 'synthetic-catalog',
            'source_digest' => str_repeat('c', 64),
        ]];
        yield 'CustomerVATInformationSource' => [CustomerVATInformationSource::class, [
            'snapshot_id' => 'synthetic',
            'raw_sha256' => str_repeat('a', 64),
            'canonical_sha256' => str_repeat('b', 64),
            'parser_version' => '1',
            'retrieved_at' => '2026-01-01T00:00:00Z',
            'requested_from' => '2026-01-01',
            'requested_to' => '2026-01-31',
            'reference' => 'synthetic-source',
        ]];
        yield 'CustomerOSSDeclarations' => [CustomerOSSDeclarations::class, [
            'revision' => 1,
            'establishment_country' => 'DE',
            'sole_establishment' => null,
            'coverage_through' => '',
            'previous_year_complete' => false,
            'destination_taxation_option_from' => '2026-01-01',
            'previous_year_assumption' => (object) ['currency' => 'EUR', 'net_amount' => '100.00'],
        ]];
        yield 'CustomerUnionOSSSummary' => [CustomerUnionOSSSummary::class, [
            'scheme_type' => 'union_oss',
            'period_key' => '2026-Q1',
            'period_start' => '2026-01-01',
            'period_end' => '2026-03-31',
            'member_state_identification' => 'DE',
            'return_currency' => 'EUR',
            'totals' => (object) [
                'taxable_amount_minor' => '0',
                'current_vat_amount_minor' => '0',
                'correction_vat_amount_minor' => '0',
                'vat_amount_minor' => '0',
            ],
            'rows' => [],
            'total_source_event_count' => 0,
            'included_source_event_count' => 0,
            'excluded_source_event_count' => 0,
        ]];
    }

    public function testTheProviderCoversEveryNullableObjectComponent(): void
    {
        $components = array_filter(
            Schema::DEFINITIONS,
            static fn (array $schema, string $name): bool =>
                !str_contains($name, ' ') && ($schema['type'] ?? null) === 'object' && ($schema['nullable'] ?? false),
            ARRAY_FILTER_USE_BOTH,
        );
        self::assertEqualsCanonicalizing(
            array_keys($components),
            array_keys(iterator_to_array(self::nullableComponents())),
        );
    }

    /**
     * @param class-string<Model> $class
     * @param array<string, mixed> $members
     */
    #[DataProvider('nullableComponents')]
    public function testEveryGetterForNullAndPresentObjects(string $class, array $members): void
    {
        $schema = (new ReflectionClass($class))->getShortName();
        $nullModels = [$class::fromJson('null'), $class::fromWire(null)];
        $wire = (object) $members;
        $presentModels = [$class::fromJson(json_encode($wire, JSON_THROW_ON_ERROR)), $class::fromWire($wire)];
        foreach ($nullModels as $model) {
            self::assertNull($model->toWire());
        }
        foreach ($presentModels as $model) {
            self::assertEquals($wire, $model->toWire());
        }

        $getters = [];
        foreach (array_keys(Schema::DEFINITIONS[$schema]['properties']) as $field) {
            $getter = 'get' . str_replace('_', '', ucwords($field, '_'));
            $getters[] = $getter;
            foreach ($nullModels as $model) {
                self::assertFalse($model->has($field), $field);
                self::assertNull($model->{$getter}(), $getter);
            }
            $expected = $members[$field] ?? null;
            foreach ($presentModels as $model) {
                self::assertSame(array_key_exists($field, $members), $model->has($field), $field);
                $actual = $model->{$getter}();
                if ($expected instanceof stdClass) {
                    self::assertEquals($expected, $actual, $getter);
                } else {
                    self::assertSame($expected, $actual, $getter);
                }
            }
        }
        $actualGetters = array_filter(
            get_class_methods($class),
            static fn (string $name): bool => str_starts_with($name, 'get'),
        );
        self::assertEqualsCanonicalizing($getters, $actualGetters);

        $requiredField = Schema::DEFINITIONS[$schema]['required'][0];
        unset($members[$requiredField]);
        $this->expectException(WireException::class);
        $this->expectExceptionMessage('Required CORE field is absent.');
        $class::fromWire((object) $members);
    }
}
