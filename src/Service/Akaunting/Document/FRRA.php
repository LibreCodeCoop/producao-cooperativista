<?php

/**
 * @copyright Copyright (c) 2023, Vitor Mattos <vitor@php.rio>
 *
 * @author Vitor Mattos <vitor@php.rio>
 *
 * @license GNU AGPL version 3 or any later version
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 *
 */

declare(strict_types=1);

namespace App\Service\Akaunting\Document;

use UnexpectedValueException;

class FRRA extends ProducaoCooperativista
{
    #[\Override]
    protected string $whoami = 'FRRA';

    #[\Override]
    protected function financialMonth(): string
    {
        return $this->dates->getAnnualFrraDueAtForWork()->format('Y-m');
    }

    protected function setUp(): self
    {
        $this->getValues()->setLockFrra(true);
        try {
            $this->getDueAt();
        } catch (UnexpectedValueException) {
            $this->changeDueAt($this->dates->getAnnualFrraDueAtForWork());
        }
        return parent::setUp();
    }

    protected function getDocumentNumber(): string
    {
        if (empty($this->documentNumber)) {
            $cooperado = $this->getCooperado();
            $this->setDocumentNumber(
                $this->whoami . '_' .
                $cooperado->getTaxNumber() .
                '-' .
                $this->dates->getAnnualFrraDueAtForWork()->format('Y-m')
            );
        }
        return $this->documentNumber;
    }

    public function save(): self
    {
        if ($this->dates->isAnnualFrraSettlement()) {
            throw new \DomainException('Na última folha do exercício, o FRRA deve integrar a produção.');
        }
        $closingNumber = 'PDC_' . $this->getCooperado()->getTaxNumber() . '-'
            . (clone $this->dates->getAnnualFrraDueAtForWork())->modify('first day of previous month')->format('Y-m');
        $settled = $this->entityManager->getConnection()->fetchOne(
            'SELECT id FROM invoices WHERE document_number = ?',
            [$closingNumber],
        );
        if ($settled) {
            throw new \DomainException('A fatura de fechamento anual já existe. Não será criada outra reserva anual.');
        }
        // A stale import must not recreate an annual reserve already promoted
        // to the closing PDC in the remote ledger.
        $response = $this->request->send(
            endpoint: '/api/documents',
            query: ['search' => 'type:bill ' . $closingNumber],
            method: 'GET',
        );
        $this->request->handleError($response);
        if (!is_array($response['data'] ?? null)) {
            throw new \DomainException('Não foi possível verificar o fechamento anual no Akaunting.');
        }
        foreach ($response['data'] as $row) {
            if (($row['document_number'] ?? '') === $closingNumber) {
                throw new \DomainException('A fatura de fechamento anual já existe no Akaunting. Reimporte os dados.');
            }
        }
        $this->coletaInvoiceNaoPago();
        if ($this->getId()) {
            $this->update();
            return $this;
        }
        $this->insert();
        return $this;
    }

    private function update(): self
    {
        if ($this->getItems() !== [] && ($this->notes['Critério competência FRRA'] ?? '') !== 'financeira') {
            throw new \DomainException('Reserva anual anterior à padronização de competência. Confira as parcelas antes de atualizar.');
        }
        $description = sprintf('Referente ao ano/mês: %s', $this->dates->getInicioProximoMes()->format('Y-m'));

        $values = $this->getValues();
        $currentFrra = $values->getFrra();

        $this
            ->setItem(
                code: 'frra',
                name: 'FRRA',
                description: $description,
                price: $currentFrra
            );

        $this->beforeSave();
        $this->persistDocument();
        return $this;
    }

    private function insert(): self
    {
        $cooperado = $this->getCooperado();
        $values = $this->getValues();
        $this
            ->setType('bill')
            ->setCategoryId((int) getenv('AKAUNTING_FRRA_CATEGORY_ID'))
            ->setStatus('draft')
            ->setIssuedAt($this->dates->getDataProcessamento()->format('Y-m-d H:i:s'))
            ->setCurrencyCode('BRL')
            ->setNote('Dia útil padrão de pagamento', sprintf('%sº', $this->dates->getPagamentoNoDiaUtil()))
            ->setNote('Previsão de pagamento no dia', $this->dates->getAnnualFrraDueAtForWork()->format('Y-m-d'))
            ->setNote('Critério competência FRRA', 'financeira')
            ->setNote('Base de cálculo', $this->numberFormatter->format($values->getBaseProducao()))
            ->setContactId($cooperado->getAkauntingContactId())
            ->setContactName($cooperado->getName())
            ->setContactTaxNumber($cooperado->getTaxNumber())
            ->setItem(
                code: 'frra',
                name: 'FRRA',
                description: sprintf('Referente ao ano/mês: %s', $this->dates->getInicioProximoMes()->format('Y-m')),
                price: $values->getFrra()
            );
        $this->beforeSave();
        $this->persistDocument();
        return $this;
    }

    private function beforeSave(): self
    {
        // Apenas aplica FRRA sob bruto de produção na Produção Cooperativista
        // paga em dezembro.
        if ($this->dates->getAnnualFrraDueAtForWork()->format('Y-m-d') !== $this->dates->hoje()->format('Y-m-d')) {
            $this->getValues()->setFrra(0);
        }
        return $this;
    }
}
