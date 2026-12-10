<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace App\Tests\Service\Akaunting\Document;

use App\Helper\Dates;
use App\Service\Akaunting\Document\AnnualFrraSettlement;
use App\Service\Akaunting\Document\Values;
use App\Service\Cooperado;
use DateTime;
use DomainException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class AnnualFrraSettlementTest extends TestCase
{
    public function testClosingMonthIsDeterminedByScheduledProductionNotWallClock(): void
    {
        $dates = new Dates(now: new DateTime('2026-12-10'));
        $dates->setInicio(new DateTime('2026-10-01'));
        self::assertTrue($dates->isAnnualFrraSettlement());
        self::assertSame('2026-12', $dates->getAnnualFrraDueAtForWork()->format('Y-m'));

        $dates->setInicio(new DateTime('2026-11-01'));
        self::assertFalse($dates->isAnnualFrraSettlement());
        self::assertSame('2027-12', $dates->getAnnualFrraDueAtForWork()->format('Y-m'));

        $dates->setInicio(new DateTime('2026-09-01'));
        self::assertFalse($dates->isAnnualFrraSettlement());
        self::assertSame('2026-12', $dates->getAnnualFrraDueAtForWork()->format('Y-m'));
    }

    public function testRetainsMonthlyLinesAndAddsTheCurrentMonthExactlyOnce(): void
    {
        $items = [
            ['id' => 10, 'item_id' => 27, 'name' => 'FRRA', 'description' => 'Referente ao ano/mês: 2026-08', 'total' => 1500.0],
            ['id' => 11, 'item_id' => 27, 'name' => 'FRRA', 'description' => 'Referente ao ano/mês: 2026-09', 'total' => 2000.0],
            ['id' => 12, 'item_id' => 42, 'name' => 'FRRA — Compensação de exercícios anteriores', 'description' => 'Compensação homologada', 'total' => -500.0],
        ];
        $result = AnnualFrraSettlement::prepare($items, 27, '2026-11', 1000.0);
        self::assertSame(400000, $result['cents']);
        self::assertCount(4, $result['items']);
        self::assertSame([10, 11, 12], array_column($result['items'], 'id'));
        self::assertSame('Referente ao ano/mês: 2026-11', $result['items'][3]['description']);
        self::assertSame($result, AnnualFrraSettlement::prepare($result['items'], 27, '2026-11', 1000.0));
    }

    public function testDuplicateReserveIsRejectedRatherThanPaidTwice(): void
    {
        $item = ['item_id' => 27, 'name' => 'FRRA', 'description' => 'Referente ao ano/mês: 2026-10', 'total' => 500.0];
        $this->expectException(DomainException::class);
        AnnualFrraSettlement::prepare([$item, $item], 27, '2026-11', 1000.0);
    }

    public function testCurrentReserveWithExtraWhitespaceIsReplacedWithoutDuplication(): void
    {
        $item = ['id' => 17, 'item_id' => 27, 'name' => 'FRRA', 'description' => 'Referente ao ano/mês:  2026-11', 'total' => 900.0];
        $result = AnnualFrraSettlement::prepare([$item], 27, '2026-11', 1000.0);

        self::assertSame(100000, $result['cents']);
        self::assertCount(1, $result['items']);
        self::assertSame(17, $result['items'][0]['id']);
        self::assertSame('Referente ao ano/mês: 2026-11', $result['items'][0]['description']);
    }

    public function testReserveWhitespaceVariantsCannotBypassDuplicateDetection(): void
    {
        $item = ['item_id' => 27, 'name' => 'FRRA', 'description' => 'Referente ao ano/mês: 2026-10', 'total' => 500.0];
        $variant = [...$item, 'description' => 'Referente ao ano/mês:  2026-10'];

        $this->expectException(DomainException::class);
        AnnualFrraSettlement::prepare([$item, $variant], 27, '2026-11', 1000.0);
    }

    public function testSeparateComplementIdentifiersArePreserved(): void
    {
        $base = ['item_id' => 27, 'name' => 'FRRA', 'description' => 'Referente ao ano/mês: 2026-10', 'total' => 500.0];
        $items = [
            $base,
            [...$base, 'description' => 'Referente ao ano/mês:  2026-10. Complemento de FRRA #1', 'total' => 100.0],
            [...$base, 'description' => 'Referente ao ano/mês: 2026-10. Complemento de FRRA #2', 'total' => 200.0],
        ];

        $result = AnnualFrraSettlement::prepare($items, 27, '2026-11', 1000.0);
        self::assertSame(180000, $result['cents']);
        self::assertCount(4, $result['items']);
    }

    public function testAggregatedReserveWithoutCompetenceIsRejected(): void
    {
        $this->expectException(DomainException::class);
        AnnualFrraSettlement::prepare([
            ['item_id' => 27, 'name' => 'FRRA', 'description' => 'FRRA acumulado', 'total' => 5000.0],
        ], 27, '2026-11', 1000.0);
    }

    public function testExistingTaxEngineUsesAnnualRemunerationWithoutChangingRateio(): void
    {
        $member = new ReflectionClass(Cooperado::class)->newInstanceWithoutConstructor();
        $member->setTaxNumber('00011122233')->setDependentes(0);
        $values = new Values(2026, 10, $member);
        $values->setBaseProducao(12000.0);
        $values->setLiquidDiscount(250.0)->setAdiantamento([['amount' => 1000.0]]);
        $values->applyAnnualFrra(4000.0, 62.50, new DateTime('2026-12-10'), 'test');

        self::assertEqualsWithDelta(12000.0, $values->getBaseProducao(), 0.001);
        self::assertEqualsWithDelta(2400.0, $values->getAuxilio(), 0.001);
        self::assertEqualsWithDelta(1000.0, $values->getFrra(), 0.001);
        self::assertEqualsWithDelta(8600.0, $values->getBruto(), 0.001);
        self::assertEqualsWithDelta(12600.0, $values->getTaxableGross(), 0.001);
        self::assertEqualsWithDelta(1695.11, $values->getInss(), 0.001);
        self::assertEqualsWithDelta(2090.11, $values->getIrpf(), 0.001);
        self::assertEqualsWithDelta(9902.28, $values->getLiquido(), 0.001);

        $values->applyAnnualFrra(4000.0, 62.50, new DateTime('2026-12-10'), 'test');
        self::assertEqualsWithDelta(9902.28, $values->getLiquido(), 0.001);
    }
}
