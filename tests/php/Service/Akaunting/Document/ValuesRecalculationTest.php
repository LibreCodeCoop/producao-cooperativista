<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace App\Tests\Service\Akaunting\Document;

use App\Service\Akaunting\Document\Values;
use App\Service\Cooperado;
use PHPUnit\Framework\TestCase;

final class ValuesRecalculationTest extends TestCase
{
    private function values(): Values
    {
        $cooperado = new class () extends Cooperado {
            public function __construct()
            {
            }
        };
        $cooperado->setTaxNumber(str_repeat('0', 11))->setDependentes(0);
        return new Values(2026, 10, $cooperado);
    }

    public function testZeroAdditionalAllocationDoesNotEraseTaxAmounts(): void
    {
        $values = $this->values();
        $values->setBaseProducao(7156.00);
        self::assertSame(5128.47, $values->getBruto());
        self::assertSame(1025.69, $values->getInss());
        self::assertSame(4102.78, $values->getBaseIrpf());
        $tax = $values->getIrpf();
        $net = $values->getLiquido();

        $values->setBaseProducao($values->getBaseProducao() + 0.0);
        self::assertSame(1025.69, $values->getInss());
        self::assertSame(4102.78, $values->getBaseIrpf());
        self::assertSame($tax, $values->getIrpf());
        self::assertSame($net, $values->getLiquido());
    }

    public function testPositiveIncomeTaxAlsoSurvivesRecalculation(): void
    {
        $values = $this->values();
        $values->setBaseProducao(12000.0);
        $tax = $values->getIrpf();
        self::assertGreaterThan(0.0, $tax);
        $values->setBaseProducao(12000.0);
        self::assertSame($tax, $values->getIrpf());
    }

    public function testChangedProductionBaseRecalculatesTaxes(): void
    {
        $values = $this->values();
        $values->setBaseProducao(6000.0);
        self::assertSame(860.0, $values->getInss());
        $values->setBaseProducao(7156.00);
        self::assertSame(1025.69, $values->getInss());
    }
}
