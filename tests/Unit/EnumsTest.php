<?php

namespace Ceneka\Arca\Tests\Unit;

use Ceneka\Arca\Enums\Concept;
use Ceneka\Arca\Enums\DocumentType;
use Ceneka\Arca\Enums\Letter;
use Ceneka\Arca\Enums\ReceptorVatCondition;
use Ceneka\Arca\Enums\VatRate;
use Ceneka\Arca\Enums\VoucherType;
use PHPUnit\Framework\TestCase;

final class EnumsTest extends TestCase
{
    public function test_the_voucher_type_matches_the_wsfev1_cbte_tipo_table(): void
    {
        $this->assertSame([
            'A' => [1, 2, 3],
            'B' => [6, 7, 8],
            'C' => [11, 12, 13],
        ], [
            'A' => [
                VoucherType::Invoice->voucherType(Letter::A),
                VoucherType::DebitNote->voucherType(Letter::A),
                VoucherType::CreditNote->voucherType(Letter::A),
            ],
            'B' => [
                VoucherType::Invoice->voucherType(Letter::B),
                VoucherType::DebitNote->voucherType(Letter::B),
                VoucherType::CreditNote->voucherType(Letter::B),
            ],
            'C' => [
                VoucherType::Invoice->voucherType(Letter::C),
                VoucherType::DebitNote->voucherType(Letter::C),
                VoucherType::CreditNote->voucherType(Letter::C),
            ],
        ]);
    }

    public function test_a_voucher_type_is_found_back_from_its_code(): void
    {
        foreach (VoucherType::cases() as $kind) {
            foreach (Letter::cases() as $letter) {
                $this->assertSame([$kind, $letter], VoucherType::fromVoucherType($kind->voucherType($letter)));
            }
        }
    }

    public function test_an_unsupported_voucher_type_is_rejected(): void
    {
        $this->expectException(\ValueError::class);

        VoucherType::fromVoucherType(4);
    }

    public function test_only_class_c_has_no_vat_breakdown(): void
    {
        $this->assertTrue(Letter::A->discriminatesVat());
        $this->assertTrue(Letter::B->discriminatesVat());
        $this->assertFalse(Letter::C->discriminatesVat());
    }

    public function test_the_receptor_vat_condition_accepts_the_documented_letters(): void
    {
        $this->assertTrue(ReceptorVatCondition::ResponsableInscripto->acceptsLetter(Letter::A));
        $this->assertFalse(ReceptorVatCondition::ResponsableInscripto->acceptsLetter(Letter::B));
        $this->assertTrue(ReceptorVatCondition::ConsumidorFinal->acceptsLetter(Letter::B));
        $this->assertFalse(ReceptorVatCondition::ConsumidorFinal->acceptsLetter(Letter::A));

        foreach (ReceptorVatCondition::cases() as $condition) {
            $this->assertTrue($condition->acceptsLetter(Letter::C));
        }
    }

    public function test_the_document_types_are_the_arca_codes(): void
    {
        $this->assertSame(80, DocumentType::Cuit->value);
        $this->assertSame(86, DocumentType::Cuil->value);
        $this->assertSame(99, DocumentType::ConsumidorFinal->value);
        $this->assertTrue(DocumentType::Cuit->hasCheckDigit());
        $this->assertFalse(DocumentType::Dni->hasCheckDigit());
        $this->assertSame('Sin identificar', DocumentType::ConsumidorFinal->label());
    }

    public function test_the_vat_rates_carry_the_alic_iva_ids(): void
    {
        $this->assertSame(5, VatRate::TwentyOne->arcaId());
        $this->assertSame(2100, VatRate::TwentyOne->basisPoints());
        $this->assertNull(VatRate::Exempt->arcaId());
        $this->assertFalse(VatRate::NotTaxed->isTaxed());
        $this->assertTrue(VatRate::Zero->isTaxed());
    }

    public function test_the_concept_decides_the_date_tolerance(): void
    {
        $this->assertSame(5, Concept::Products->dateToleranceDays());
        $this->assertSame(10, Concept::Services->dateToleranceDays());
        $this->assertSame(10, Concept::ProductsAndServices->dateToleranceDays());
        $this->assertFalse(Concept::Products->includesServices());
    }
}
