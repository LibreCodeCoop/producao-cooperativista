<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\Akaunting\Document\ProducaoCooperativista as ProductionDocument;
use App\Service\Akaunting\Document\Values;
use App\Service\Cooperado;
use App\Service\ProducaoCooperativista;
use DateTime;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ProducaoCooperativistaCsvTest extends TestCase
{
    private function member(string $taxNumber, string $name, float $base): Cooperado
    {
        $member = new ReflectionClass(Cooperado::class)->newInstanceWithoutConstructor();
        $member->setTaxNumber($taxNumber)->setName($name)->setDependentes(0);
        $values = new Values(2026, 10, $member);
        $values->setBaseProducao($base);
        $document = new ReflectionClass(ProductionDocument::class)->newInstanceWithoutConstructor();
        $document->setValues($values)->setDocumentNumber('PDC_' . $taxNumber . '-2026-11');
        $member->setProducaoCooperativista($document);

        return $member;
    }

    public function testMixedAnnualCloseKeepsCsvFieldsAlignedInEitherOrder(): void
    {
        $cpf = $this->member('00011122233', 'Pessoa fisica', 12000.0);
        $cpf->getProducaoCooperativista()->getValues()->applyAnnualFrra(4000.0, 62.5, new DateTime('2026-12-10'), 'test-revision');
        $cnpj = $this->member('00011122233344', 'Pessoa juridica', 1234.5);
        $cnpj->getProducaoCooperativista()->getValues()->setAdiantamento([['amount' => 34.5]]);

        foreach ([[$cpf, $cnpj], [$cnpj, $cpf]] as $members) {
            $service = $this->createPartialMock(ProducaoCooperativista::class, ['getProducaoCooperativista']);
            $service->expects(self::once())->method('getProducaoCooperativista')->willReturn($members);

            $rows = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', '\\'), explode("\n", $service->exportToCsv()));
            $header = array_shift($rows);
            self::assertContains('frra_pagamento', $header);
            self::assertContains('frra_revisao', $header);
            $byTaxNumber = [];
            foreach ($rows as $row) {
                self::assertCount(count($header), $row);
                $record = array_combine($header, $row);
                $byTaxNumber[$record['tax_number']] = $record;
            }

            self::assertSame('4000', $byTaxNumber['00011122233']['frra_pagamento']);
            self::assertSame('test-revision', $byTaxNumber['00011122233']['frra_revisao']);
            self::assertSame('', $byTaxNumber['00011122233344']['frra_pagamento']);
            self::assertSame('', $byTaxNumber['00011122233344']['frra_revisao']);
            self::assertSame('1200', $byTaxNumber['00011122233344']['liquido']);
            self::assertSame('PDC_00011122233344-2026-11', $byTaxNumber['00011122233344']['document_number']);
        }
    }

    public function testRegularCsvRetainsTheExistingSchema(): void
    {
        $member = $this->member('00011122233344', 'Pessoa juridica', 1000.0);
        $service = $this->createPartialMock(ProducaoCooperativista::class, ['getProducaoCooperativista']);
        $service->expects(self::once())->method('getProducaoCooperativista')->willReturn([$member]);
        $rows = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', '\\'), explode("\n", $service->exportToCsv()));

        self::assertCount(2, $rows);
        self::assertSame(array_keys($member->getProducaoCooperativista()->getValues()->toArray()), $rows[0]);
        self::assertCount(count($rows[0]), $rows[1]);
    }
}
