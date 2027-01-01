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

use Impostos\Service\INSS;
use Impostos\Service\IRPF;
use App\Service\Calculation\DecimalAllocation;
use App\Service\Cooperado;

/**
 * @method self setAuxilio(float $value)
 * @method float getAuxilio()
 * @method self setBaseIrpf(float $value)
 * @method float getBaseIrpf()
 * @method float getBaseProducao()
 * @method self setBruto(float $value)
 * @method float getBruto()
 * @method self setCooperado(Cooperado $value)
 * @method Cooperado getCooperado()
 * @method self setDocumentNumber(string $value)
 * @method string getDocumentNumber()
 * @method self setFrra(float $value)
 * @method float getFrra()
 * @method self setFrraDocumentNumber(float $value)
 * @method float getFrraDocumentNumber()
 * @method self setLiquidDiscount(float $value)
 * @method float getLiquidDiscount()
 * @method self setInss(float $value)
 * @method float getInss()
 * @method self setIrpf(float $value)
 * @method float getIrpf()
 * @method self setLockFrra(bool $value)
 * @method bool getLockFrra()
 * @method self setLiquido(float $value)
 * @method float getLiquido()
 * @method self setAdiantamento()
 * @method array getAdiantamento()
 */
class Values
{
    private ?float $auxilio = 0;
    private ?float $baseIrpf = 0;
    private ?float $baseProducao = 0;
    private ?float $bruto = 0;
    private ?string $documentNumber = '';
    private ?float $frra = 0;
    private ?string $frraDocumentNumber = '';
    private ?float $inss = 0;
    private ?float $irpf = 0;
    private ?float $liquido = 0;
    private ?float $liquidDiscount = 0;
    private ?array $adiantamento = [];
    private bool $lockFrra = false;
    private float $annualFrraPayment = 0.0;
    private float $capitalSocialDeduction = 0.0;
    private ?int $settlementTaxYear = null;
    private ?int $settlementTaxMonth = null;
    private string $annualFrraRevision = '';
    private const int STATUS_NEED_TO_UPDATE = 0;
    private const int STATUS_UPDATING = 1;
    private const int STATUS_UPDATED = 2;
    private int $updated = self::STATUS_UPDATED;

    public function __construct(
        private ?int $anoFiscal,
        private ?int $mes,
        private ?Cooperado $cooperado
    ) {
    }

    public function __call($name, $arguments)
    {
        if (!preg_match('/^(?<type>get|set)(?<property>.+)/', $name, $matches)) {
            throw new \LogicException(sprintf('Cannot set non existing property %s->%s = %s.', static::class, $name, var_export($arguments, true)));
        }
        $property = lcfirst($matches['property']);
        if (!property_exists($this, $property)) {
            throw new \LogicException(sprintf('Cannot set non existing property %s->%s = %s.', static::class, $name, var_export($arguments, true)));
        }
        if ($matches['type'] === 'get') {
            if ($this->updated === self::STATUS_NEED_TO_UPDATE) {
                $this->calculaLiquido();
            }
            return $this->{$property};
        }
        if (isset($this->{$property}) && $this->{$property} === $arguments[0]) {
            return $this;
        }
        if ($this->updated !== self::STATUS_UPDATING) {
            $this->updated = self::STATUS_NEED_TO_UPDATE;
        }
        $this->{$property} = $arguments[0] ?? null;
        return $this;
    }

    public function setUpdated(): self
    {
        $this->updated = self::STATUS_UPDATED;
        return $this;
    }

    public function calculaLiquido(): void
    {
        $this->updated = self::STATUS_UPDATING;

        if (strlen($this->cooperado->getTaxNumber()) === 11) {
            $base = self::brl($this->getBaseProducao());
            if (!$this->lockFrra) {
                $this->setFrra(self::brl($base / 12));
            }
            $this->setAuxilio(self::brl($base * 0.2));
            $this->setBruto(self::brl($base - $this->getAuxilio() - $this->getFrra()));
        } else {
            $this->setBruto(self::brl($this->getBaseProducao()));
        }

        $liquido = bcsub(
            bcsub(
                DecimalAllocation::decimal($this->getBruto()),
                DecimalAllocation::decimal($this->getLiquidDiscount()),
                12,
            ),
            DecimalAllocation::decimal($this->getTotalAdiantamento()),
            12,
        );
        if (strlen($this->cooperado->getTaxNumber()) === 11) {
            $liquido = bcadd(
                bcsub(
                    bcsub(
                        $liquido,
                        DecimalAllocation::decimal($this->getInss()),
                        12,
                    ),
                    DecimalAllocation::decimal($this->getIrpf()),
                    12,
                ),
                DecimalAllocation::decimal($this->getAuxilio()),
                12,
            );
        }
        $liquido = bcsub(
            bcadd($liquido, DecimalAllocation::decimal($this->annualFrraPayment), 12),
            DecimalAllocation::decimal($this->capitalSocialDeduction),
            12,
        );
        $this->setLiquido(self::brl((float) $liquido));
        $this->setUpdated();
    }

    private static function brl(float $amount): float
    {
        return DecimalAllocation::amount(DecimalAllocation::cents($amount));
    }

    private function getTotalAdiantamento(): float
    {
        $total = '0';
        foreach ($this->getAdiantamento() as $linha) {
            $total = bcadd($total, DecimalAllocation::decimal($linha['amount']), 12);
        }
        return self::brl((float) $total);
    }

    /**
     * When change the base all values will be set to zero
     */
    public function setBaseProducao(float $baseProducao, bool $reset = true): self
    {
        if ($reset || $baseProducao !== $this->baseProducao) {
            $this->updated = self::STATUS_NEED_TO_UPDATE;
        }
        $this->baseProducao = $baseProducao;
        if (!$reset) {
            return $this;
        }

        $this->auxilio = 0;
        $this->baseIrpf = 0;
        $this->bruto = 0;
        $this->frra = 0;
        $this->inss = 0;
        $this->irpf = 0;
        $this->liquido = 0;

        $this->calculaImpostos();
        return $this;
    }

    /**
     * Release of already retained reserves is remuneration, not a new rateio
     * base. Keep auxílio and the monthly 1/12 reserve unchanged.
     */
    public function applyAnnualFrra(
        float $payment,
        float $capitalDeduction,
        \DateTime $paymentDate,
        string $sourceRevision
    ): void {
        $this->annualFrraPayment = self::brl($payment);
        $this->capitalSocialDeduction = self::brl($capitalDeduction);
        $this->settlementTaxYear = (int) $paymentDate->format('Y');
        $this->settlementTaxMonth = (int) $paymentDate->format('m');
        $this->annualFrraRevision = $sourceRevision;
        $this->updated = self::STATUS_NEED_TO_UPDATE;
        $this->calculaImpostos();
    }

    public function getTaxableGross(): float
    {
        return self::brl($this->getBruto() + $this->annualFrraPayment);
    }

    public function calculaImpostos(): void
    {
        if (strlen($this->cooperado->getTaxNumber()) > 11) {
            return;
        }
        $inss = new INSS($this->settlementTaxYear ?? $this->anoFiscal);
        $irpf = new IRPF(
            $this->settlementTaxYear ?? $this->anoFiscal,
            $this->settlementTaxMonth ?? $this->mes
        );

        $taxableGross = $this->getTaxableGross();
        $this->setInss(self::brl($inss->calcula($taxableGross)));
        $this->setBaseIrpf(self::brl($irpf->calculaBase(
            $taxableGross,
            $this->getInss(),
            $this->getCooperado()->getDependentes(),
        )));
        $this->setIrpf(self::brl($irpf->calcula($this->getBaseIrpf(), $this->getCooperado()->getDependentes())));
        $this->calculaLiquido();
    }

    public function toArray(): array
    {
        $cooperado = $this->getCooperado();
        return [
            'akaunting_contact_id' => $cooperado->getAkauntingContactId(),
            'auxilio' => $this->getAuxilio(),
            'base_irpf' => $this->getBaseIrpf(),
            'base_producao' => $this->getBaseProducao(),
            'bruto' => $this->getBruto(),
            'dependentes' => $cooperado->getDependentes(),
            'document_number' => $this->getDocumentNumber(),
            'peso' => $cooperado->getWeight(),
            'frra' => $this->getFrra(),
            ...($this->annualFrraRevision !== '' ? [
                'frra_pagamento' => $this->annualFrraPayment,
                'capital_social' => $this->capitalSocialDeduction,
                'base_tributavel' => $this->getTaxableGross(),
                'ano_tributario' => $this->settlementTaxYear ?? $this->anoFiscal,
                'mes_tributario' => $this->settlementTaxMonth ?? $this->mes,
                'frra_revisao' => $this->annualFrraRevision,
            ] : []),
            'liquid_discount' => $this->getLiquidDiscount(),
            'inss' => $this->getInss(),
            'irpf' => $this->getIrpf(),
            'adiantamento' => array_map(fn ($i) => ['amount' => $i['amount']], $this->getAdiantamento()),
            'liquido' => $this->getLiquido(),
            'name' => $cooperado->getName(),
            'tax_number' => $cooperado->getTaxNumber(),
        ];
    }
}
