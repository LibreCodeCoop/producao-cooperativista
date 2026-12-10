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

use DateTime;
use Doctrine\DBAL\ParameterType;
use UnexpectedValueException;

class ProducaoCooperativista extends ADocument
{
    #[\Override]
    protected string $whoami = 'PDC';

    /**
     * The payable's accounting month and the PDC number are intentionally
     * separate: work in September uses October income and is paid in November.
     * Legacy work months retain their original accounting-month behavior.
     */
    private const string PAYMENT_MONTH_FROM_WORK_MONTH = '2026-09';

    private function usesPaymentMonthAccounting(): bool
    {
        return $this->dates->getInicio()->format('Y-m') >= self::PAYMENT_MONTH_FROM_WORK_MONTH;
    }

    /**
     * @var array<int, array{category_id: int, category_name: string, amount: float, document_number: string, due_at: ?string}>
     */
    private array $liquidDiscounts = [];

    /** @var array<string,mixed>|null */
    private ?array $annualSource = null;
    private bool $annualSourceIsProduction = false;
    /** @var list<array<string,mixed>> */
    private array $annualFrraItems = [];
    private bool $annualSourceLoaded = false;

    private function isAnnualSettlement(): bool
    {
        return $this->whoami === 'PDC'
            && strlen($this->getCooperado()->getTaxNumber()) === 11
            && $this->dates->isAnnualFrraSettlement();
    }

    private function annualSourceNumber(): string
    {
        return 'FRRA_' . $this->getCooperado()->getTaxNumber() . '-'
            . $this->dates->getAnnualFrraDueAtForWork()->format('Y-m');
    }

    /** Preview reads staging only; publication checks the remote state again. */
    private function loadAnnualSource(): void
    {
        if ($this->annualSourceLoaded) {
            return;
        }
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT id, document_number, type, category_id, contact_id, tax_number, currency_code, archive, metadata '
            . 'FROM invoices WHERE document_number IN (?, ?)',
            [$this->annualSourceNumber(), $this->getDocumentNumber()],
        );
        if (count($rows) > 1) {
            throw new \DomainException('Há fatura anual e PDC simultâneas. Concilie antes do fechamento.');
        }
        if ($rows === []) {
            $this->annualSourceLoaded = true;
            return;
        }
        $row = $rows[0];
        $data = json_decode((string) $row['metadata'], true, flags: JSON_THROW_ON_ERROR);
        $production = $row['document_number'] === $this->getDocumentNumber();
        $category = (int) getenv($production
            ? 'AKAUNTING_PRODUCAO_COOPERATIVISTA_CATEGORY_ID'
            : 'AKAUNTING_FRRA_CATEGORY_ID');
        if ($row['type'] !== 'bill' || (int) $row['category_id'] !== $category
            || (int) $row['contact_id'] !== $this->getCooperado()->getAkauntingContactId()
            || $row['tax_number'] !== $this->getCooperado()->getTaxNumber()
            || $row['currency_code'] !== 'BRL' || (int) $row['archive'] !== 0
            || (int) ($data['company_id'] ?? 0) !== (int) getenv('AKAUNTING_COMPANY_ID')
            || !is_array($data['items']['data'] ?? null)
            || (!$production && ($data['status'] ?? '') !== 'draft')
            || ($production && !in_array($data['status'] ?? '', ['draft', 'sent', 'paid', 'partial', 'unpaid', 'overdue'], true))) {
            throw new \DomainException('Fatura de FRRA/PDC não corresponde à identidade ou ao estado esperado.');
        }
        if (!$production && !str_contains((string) ($data['notes'] ?? ''), 'Critério competência FRRA: financeira')) {
            throw new \DomainException('A competência dos itens da reserva anual precisa ser conciliada antes do fechamento.');
        }
        if ($production && !str_contains((string) ($data['notes'] ?? ''), 'Produção realizada no mês: '
            . $this->dates->getInicio()->format('Y-m'))) {
            throw new \DomainException('A PDC existente não identifica o mês trabalhado.');
        }
        $this->annualSource = $data;
        $this->annualSourceIsProduction = $production;
        $this->annualSourceLoaded = true;
        $this->setId((int) $row['id']);
    }

    /**
     * Release the reserve into the existing calculation without increasing
     * the economic allocation, monthly reserve or auxílio.
     */
    public function applyAnnualFrra(): void
    {
        if (!$this->isAnnualSettlement()) {
            return;
        }
        $this->loadAnnualSource();
        $values = $this->getValues();
        $source = $this->annualSource['items']['data'] ?? [];
        $prepared = AnnualFrraSettlement::prepare(
            $source,
            $this->getItemId('frra'),
            $this->dates->getInicioProximoMes()->format('Y-m'),
            $values->getFrra(),
        );
        $this->annualFrraItems = $prepared['items'];
        $capital = 0;
        if ($this->annualSourceIsProduction) {
            // A consolidated PDC is evidence of approved manual deductions.
            // Use them for reconciliation, but never overwrite this document.
            $discounts = 0;
            $advances = [];
            foreach ($source as $item) {
                if (AnnualFrraSettlement::isReserve($item, $this->getItemId('frra'))
                    || AnnualFrraSettlement::isCompensation($item)) {
                    continue;
                }
                $id = (int) $item['item_id'];
                $cents = \App\Service\Calculation\DecimalAllocation::cents($item['total']);
                if (in_array($id, [$this->getItemId('bruto'), $this->getItemId('Auxílio'),
                    $this->getItemId('INSS'), $this->getItemId('IRRF')], true)) {
                    continue;
                }
                if ($cents >= 0) {
                    throw new \DomainException('Item positivo adicional na PDC anual exige conferência.');
                }
                if ($id === (int) getenv('AKAUNTING_CAPITAL_SOCIAL_ITEM_ID')) {
                    $capital -= $cents;
                    continue;
                }
                $name = (string) ($item['name'] ?? '');
                if ($name === 'Adiantamento' || str_starts_with($name, 'Amortização de adiantamento')
                    || str_starts_with($name, 'Amortização parcial de adiantamento')) {
                    $advances[] = [
                        'amount' => -$cents / 100,
                        'document_number' => (string) ($this->annualSource['document_number'] ?? ''),
                        'due_at' => $this->getDueAt()->format('Y-m-d'),
                    ];
                    continue;
                }
                if ($id !== $this->getItemId('desconto')) {
                    throw new \DomainException('Desconto não classificado na PDC anual.');
                }
                $discounts -= $cents;
            }
            $values->setAdiantamento($advances)->setLiquidDiscount($discounts / 100);
        } else {
            foreach ($source as $item) {
                if (!AnnualFrraSettlement::isReserve($item, $this->getItemId('frra'))
                    && !AnnualFrraSettlement::isCompensation($item)) {
                    throw new \DomainException('Fatura anual contém outros itens; confira antes de reaproveitá-la.');
                }
            }
        }
        $values->applyAnnualFrra(
            $prepared['cents'] / 100,
            $capital / 100,
            $this->annualSourceIsProduction
                ? new DateTime((string) $this->annualSource['due_at'])
                : $this->dates->getDataPagamento(),
            hash('sha256', json_encode([
                $this->annualSource['id'] ?? null,
                $this->annualSource['status'] ?? null,
                AnnualFrraSettlement::revision($source),
            ], JSON_THROW_ON_ERROR)),
        );
    }

    #[\Override]
    protected function expectedRemoteDocumentNumber(): string
    {
        return $this->isAnnualSettlement() && $this->annualSource !== null && !$this->annualSourceIsProduction
            ? $this->annualSourceNumber()
            : parent::expectedRemoteDocumentNumber();
    }

    #[\Override]
    protected function assertRemoteUpdatePolicy(array $existing): void
    {
        if (!$this->isAnnualSettlement()) {
            parent::assertRemoteUpdatePolicy($existing);
            return;
        }
        if ($this->annualSource === null || $this->annualSourceIsProduction
            || ($existing['status'] ?? '') !== 'draft'
            || (int) ($existing['category_id'] ?? 0) !== (int) getenv('AKAUNTING_FRRA_CATEGORY_ID')
            || (string) ($existing['due_at'] ?? '') !== (string) ($this->annualSource['due_at'] ?? '')
            || ($existing['contact_tax_number'] ?? '') !== $this->getCooperado()->getTaxNumber()
            || ($existing['currency_code'] ?? '') !== 'BRL'
            || !is_array($existing['transactions']['data'] ?? null)
            || $existing['transactions']['data'] !== []
            || !is_array($existing['items']['data'] ?? null)
            || AnnualFrraSettlement::revision($existing['items']['data'])
                !== AnnualFrraSettlement::revision($this->annualSource['items']['data'])
            || (string) ($existing['notes'] ?? '') !== (string) ($this->annualSource['notes'] ?? '')) {
            throw new \DomainException('A fatura anual mudou ou não pode ser reaproveitada. Reimporte e confira.');
        }
    }

    /** Do not create another obligation when imported data is stale. */
    private function assertAnnualRemoteTarget(): void
    {
        foreach ([$this->annualSourceNumber(), $this->getDocumentNumber()] as $number) {
            $result = $this->request->send(
                endpoint: '/api/documents',
                query: ['search' => 'type:bill ' . $number],
                method: 'GET',
            );
            $this->request->handleError($result);
            if (!is_array($result['data'] ?? null)) {
                throw new \DomainException('Não foi possível verificar a existência da fatura anual.');
            }
            $matches = array_values(array_filter($result['data'], static fn (array $row): bool =>
                ($row['document_number'] ?? '') === $number));
            if ($number === $this->annualSourceNumber() && $this->annualSource !== null) {
                if (count($matches) !== 1 || (int) $matches[0]['id'] !== $this->getId()) {
                    throw new \DomainException('A fatura anual diverge da importação.');
                }
            } elseif ($matches !== []) {
                throw new \DomainException('Já existe documento de fechamento. Reimporte e concilie.');
            }
        }
    }


    #[\Override]
    protected function financialMonth(): string
    {
        // The *income* feeding this production is from the following month.
        // The resulting cooperator payable belongs to the payment month, not
        // to the earlier income month. Keep old documents' month untouched.
        return $this->usesPaymentMonthAccounting()
            ? $this->getDueAt()->format('Y-m')
            : $this->dates->getInicioProximoMes()->format('Y-m');
    }

    public function save(): self
    {
        if ($this->isAnnualSettlement()) {
            $this->applyAnnualFrra();
            if ($this->annualSourceIsProduction) {
                throw new \DomainException('A produção anual já está consolidada. Confira a prévia; não publique novamente.');
            }
            $this->assertAnnualRemoteTarget();
            $this->loadedFromAkaunting = true;
            $this->action = $this->annualSource === null ? self::ACTION_CREATE : self::ACTION_UPDATE;
            foreach ($this->annualFrraItems as $item) {
                $this->setItem(
                    itemId: (int) $item['item_id'],
                    id: isset($item['id']) ? (int) $item['id'] : null,
                    name: $item['name'],
                    description: $item['description'],
                    price: (float) $item['total'],
                );
            }
            if ($this->annualSource !== null) {
                $this->setNote('Histórico da fatura acumuladora', (string) ($this->annualSource['notes'] ?? ''));
            }
        } else {
            $this->somaItensExtras();
        }
        $this->populateProducaoCooperativistaWithDefault();
        parent::save();
        $cooperado = $this->getCooperado();
        if (strlen($cooperado->getTaxNumber()) === 11) {
            $cooperado
                ->getInssIrpf()
                ->saveFromDocument($this);
        }
        return $this;
    }

    protected function somaItensExtras(): void
    {
        $extras = array_reduce($this->getItems(), function (float $total, array $item) {
            $exclude = [
                $this->getItemId('Auxílio'),
                $this->getItemId('bruto'),
            ];
            if (!in_array($item['item_id'], $exclude) && $item['total'] > 0) {
                $total += $item['total'];
            }
            return $total;
        }, 0);

        // FRRA do mês não deve ser calculado em cima dos extras para
        // para evitar de calcular FRRA em cima de FRRA
        // Trava o cálculo do FRRA para que ele não seja alterado
        $this->getValues()->setLockFrra(true);

        $bruto = $this->getValues()->getBruto();

        // Adiciona os itens extras para calcular os impostos
        $baseProducao = $this->getValues()->getBaseProducao();
        $this->getValues()->setBaseProducao(
            $baseProducao
            + $extras,
            false
        );

        $this->getValues()->calculaImpostos();

        // Tira os itens extras do bruto para não impactar no somatório dos
        // itens no Akaunting. Isto só deve ser feito se o bruto não for zero.
        //
        // Caso em que o bruto foi zero que gerou esta observação:
        // Criado nota de FRRA de dezembro, não tem bruto ainda, só os FRRA de
        // cada mês, logo, o cálculo será errado se subtrair os extras do bruto.
        if ($bruto !== 0) {
            $this->getValues()->setBruto(
                $this->getValues()->getBruto()
                - $extras
            );
        }
        // Marca os valores como atualizados para que o bruto não seja
        // recalculado
        $this->getValues()->setUpdated();
    }

    protected function setUp(): self
    {
        try {
            $this->getDueAt();
        } catch (UnexpectedValueException) {
            $this->changeDueAt($this->dates->getDataPagamento());
        }
        // A preview must only read the imported snapshot. Reconcile with Akaunting
        // when save() explicitly prepares a document for publication.
        return $this;
    }

    /**
     * @param list<array<string, mixed>>|null $rows Shared bill data preloaded once per calculation.
     */
    public function updateLiquidDiscounts(?array $rows = null): self
    {
        $this->liquidDiscounts = [];
        $this->values->setLiquidDiscount(0);

        $rows ??= $this->getLiquidDiscountRows();
        if (!$rows) {
            return $this;
        }

        $selectedDiscounts = [];
        foreach ($rows as $row) {
            $categoryId = (int) ($row['category_id'] ?? 0);
            if ($categoryId <= 0) {
                continue;
            }

            $metadata = $this->decodeInvoiceMetadata($row['metadata'] ?? null);
            $notes = $metadata['notes'] ?? null;
            if (!is_string($notes) || $notes === '') {
                continue;
            }

            foreach ($this->extractLiquidDiscountMatches($notes) as $match) {
                if ($match['CPF'] !== $this->getCooperado()->getTaxNumber()) {
                    continue;
                }

                $selectedDiscounts[] = [
                    'category_id' => $categoryId,
                    'category_name' => (string) ($row['category_name'] ?? ''),
                    'amount' => $match['value'],
                    'document_number' => (string) ($row['document_number'] ?? ''),
                    'due_at' => isset($row['due_at']) ? (string) $row['due_at'] : null,
                ];
                break;
            }
        }

        if (empty($selectedDiscounts)) {
            return $this;
        }

        $this->liquidDiscounts = $selectedDiscounts;
        $totalLiquidDiscount = array_reduce(
            $this->liquidDiscounts,
            fn (float $carry, array $discount): float => $carry + $discount['amount'],
            0.0
        );
        $this->values->setLiquidDiscount($totalLiquidDiscount);

        return $this;
    }

    /**
     * Fetch eligible discount bills once and pass the same rows to each cooperado.
     *
     * @return list<array<string, mixed>>
     */
    public function getLiquidDiscountRows(): array
    {
        $categoryIds = $this->getLiquidDiscountCategoryIds();
        if (!$categoryIds) {
            return [];
        }

        $select = $this->entityManager->getConnection()->createQueryBuilder();
        $select->select('i.id')
            ->addSelect('i.category_id')
            ->addSelect('i.category_name')
            ->addSelect('i.document_number')
            ->addSelect('i.due_at')
            ->addSelect('i.metadata')
            ->from('invoices', 'i')
            ->where("i.type = 'bill'")
            ->andWhere($select->expr()->eq(
                'i.transaction_of_month',
                $select->createNamedParameter($this->dates->getInicioProximoMes()->format('Y-m'))
            ))
            ->orderBy('i.category_id', 'ASC')
            ->addOrderBy('i.id', 'DESC');

        $categoryParameters = array_map(
            fn (int $categoryId): string => $select->createNamedParameter($categoryId, ParameterType::INTEGER),
            $categoryIds
        );
        $select->andWhere($select->expr()->in('i.category_id', $categoryParameters));

        return $select->executeQuery()->fetchAllAssociative();
    }

    /**
     * @return int[]
     */
    private function getLiquidDiscountCategoryIds(): array
    {
        $liquidDiscountParentId = (int) getenv('AKAUNTING_PARENT_DESCONTO_LIQUIDO_CATEGORY_ID');
        if ($liquidDiscountParentId <= 0) {
            return [];
        }

        $categoryIds = $this->getDescendantCategoryIds($liquidDiscountParentId);
        $categoryIds = array_map(intval(...), $categoryIds);
        $categoryIds = array_filter($categoryIds, fn (int $id): bool => $id > 0);
        return array_values(array_unique($categoryIds));
    }

    /**
     * @return int[]
     */
    private function getDescendantCategoryIds(int $rootCategoryId): array
    {
        $select = $this->entityManager->getConnection()->createQueryBuilder();
        $rows = $select->select('c.id', 'c.parent_id')
            ->from('categories', 'c')
            ->where($select->expr()->eq('c.type', $select->createNamedParameter('expense')))
            ->andWhere($select->expr()->eq('c.enabled', $select->createNamedParameter(1, ParameterType::INTEGER)))
            ->executeQuery()
            ->fetchAllAssociative();

        $childrenByParent = [];
        foreach ($rows as $row) {
            $parentId = $row['parent_id'];
            if ($parentId === null) {
                continue;
            }
            $childrenByParent[(int) $parentId][] = (int) $row['id'];
        }

        $pending = $childrenByParent[$rootCategoryId] ?? [];
        $descendants = [];
        while (!empty($pending)) {
            $currentId = array_pop($pending);
            if (isset($descendants[$currentId])) {
                continue;
            }
            $descendants[$currentId] = $currentId;
            foreach ($childrenByParent[$currentId] ?? [] as $childId) {
                $pending[] = $childId;
            }
        }
        return array_values($descendants);
    }

    private function decodeInvoiceMetadata(mixed $metadata): array
    {
        if (is_array($metadata)) {
            return $metadata;
        }
        if (!is_string($metadata) || $metadata === '') {
            return [];
        }

        $decoded = json_decode($metadata, true);
        if (!is_array($decoded)) {
            return [];
        }
        return $decoded;
    }

    /**
     * @return array<int, array{CPF: string, value: float}>
     */
    private function extractLiquidDiscountMatches(string $text): array
    {
        $matches = [];
        $pattern = '/^Cooperado: .*CPF: (?<CPF>\d+)[,;]? Valor: (R\$ ?)?(?<value>.*)$/i';
        foreach (explode("\n", $text) as $row) {
            if (!preg_match($pattern, $row, $match)) {
                continue;
            }
            $matches[] = [
                'CPF' => $match['CPF'],
                'value' => $this->parseMoneyValue($match['value']),
            ];
        }
        return $matches;
    }

    private function parseMoneyValue(string $value): float
    {
        // Never silently turn a decimal dot into a thousands separator:
        // "1592.65" used to be interpreted as 159265.
        $normalized = preg_replace('/\s+/u', '', trim($value));
        $normalized = preg_replace('/^R\$/i', '', $normalized ?? '') ?? '';

        if (!preg_match('/\A-?(?:[0-9]+(?:,[0-9]{1,2})?|[0-9]{1,3}(?:\.[0-9]{3})+(?:,[0-9]{1,2})?)\z/', $normalized)) {
            throw new \InvalidArgumentException(
                'Valor monetário de desconto líquido inválido. Use vírgula para centavos e ponto apenas para milhares.'
            );
        }

        $amount = (float) str_replace(',', '.', str_replace('.', '', $normalized));
        if (!is_finite($amount)) {
            throw new \InvalidArgumentException('Valor monetário de desconto líquido fora do intervalo permitido.');
        }

        return $amount;
    }

    protected function getDocumentNumber(): string
    {
        if (empty($this->documentNumber)) {
            // The identifier follows the *income month*, not the payout
            // month. Historical FRRA drafts were renumbered separately;
            // the compatibility guard in ADocument still blocks any collision.
            $this->setDocumentNumber(
                'PDC_' . $this->getCooperado()->getTaxNumber()
                . '-' . $this->dates->getInicioProximoMes()->format('Y-m')
            );
        }
        return $this->documentNumber;
    }

    /**
     * The identifier used by the publisher, exposed for read-only reconciliation.
     * This does not call the Akaunting API or create a document.
     */
    public function getPreviewDocumentNumber(): string
    {
        return $this->getDocumentNumber();
    }

    private function populateProducaoCooperativistaWithDefault(): self
    {
        $cooperado = $this->getCooperado();
        $values = $this->getValues();
        $this
            ->setType('bill')
            ->setCategoryId((int) getenv('AKAUNTING_PRODUCAO_COOPERATIVISTA_CATEGORY_ID'))
            ->setStatus('draft')
            ->setIssuedAt($this->dates->getDataProcessamento()->format('Y-m-d H:i:s'))
            ->setCurrencyCode('BRL')
            ->setNote('Data geração', $this->dates->getDataProcessamento()->format('Y-m-d'))
            ->setNote('Produção realizada no mês', $this->dates->getInicio()->format('Y-m'))
            ->setNote('Competência', $this->dates->getInicioProximoMes()->format('Y-m'))
            ->setNote('Notas dos clientes pagas no mês', $this->dates->getInicioProximoMes()->format('Y-m'))
            ->setNote('Dia útil padrão de pagamento', sprintf('%sº', $this->dates->getPagamentoNoDiaUtil()))
            ->setNote('Previsão de pagamento no dia', $this->dates->getDataPagamento()->format('Y-m-d'))
            ->setNote('Base de cálculo', $this->numberFormatter->format($values->getBaseProducao()))
            ->setContactId($cooperado->getAkauntingContactId())
            ->setContactName($cooperado->getName())
            ->setContactTaxNumber($cooperado->getTaxNumber())
            ->insereLiquidDiscounts()
            ->aplicaAdiantamentos()
            ->setItem(
                code: 'bruto',
                name: 'Bruto produção',
                price: $values->getBruto()
            );
        $this->setTaxes();
        $this->coletaInvoiceNaoPago();
        if (strlen($cooperado->getTaxNumber()) <= 11) {
            if (!$this->isAnnualSettlement()) {
                $this->setNote('FRRA', $this->numberFormatter->format($values->getFrra()));
            }
            $this
                ->setItem(
                    code: 'Auxílio',
                    name: 'Ajuda de custo',
                    price: $values->getAuxilio()
                );
        }
        if ($this->getDueAt()->format('Y-m-d H:i:s') < $this->getIssuedAt()) {
            $this->setIssuedAt($this->getDueAt()->format('Y-m-d H:i:s'));
        }
        return $this;
    }

    private function insereLiquidDiscounts(): self
    {
        if (empty($this->liquidDiscounts)) {
            $totalLiquidDiscount = $this->values->getLiquidDiscount();
            if ($totalLiquidDiscount) {
                $this->setItem(
                    itemId: $this->getItemId('desconto'),
                    name: 'Desconto líquido',
                    price: -$totalLiquidDiscount,
                    order: 10
                );
            }
            return $this;
        }

        foreach ($this->liquidDiscounts as $discount) {
            $description = $this->buildLiquidDiscountDescription($discount);
            $this->setItem(
                itemId: $this->getItemId('desconto'),
                name: $this->getLiquidDiscountItemName($discount),
                description: $description,
                price: -$discount['amount'],
                order: 10
            );
        }
        return $this;
    }

    /**
     * @param array{category_id: int, category_name: string, amount: float, document_number: string, due_at: ?string} $discount
     */
    private function getLiquidDiscountItemName(array $discount): string
    {
        if ($discount['category_name'] === '') {
            return 'Desconto líquido';
        }

        $parts = array_values(array_filter(
            array_map(trim(...), explode('>', $discount['category_name'])),
            fn (string $part): bool => $part !== ''
        ));
        $itemName = array_pop($parts);
        if (!is_string($itemName) || $itemName === '') {
            return 'Desconto líquido';
        }

        return $itemName;
    }

    /**
     * @param array{category_id: int, category_name: string, amount: float, document_number: string, due_at: ?string} $discount
     */
    private function buildLiquidDiscountDescription(array $discount): string
    {
        $parts = [];
        if ($discount['category_name'] !== '') {
            $parts[] = 'Categoria: ' . $discount['category_name'];
        } else {
            $parts[] = 'Categoria ID: ' . $discount['category_id'];
        }
        if ($discount['document_number'] !== '') {
            $parts[] = 'Número: ' . $discount['document_number'];
        }
        if ($discount['due_at']) {
            $dueAt = new DateTime($discount['due_at']);
            $parts[] = 'Data: ' . $dueAt->format('Y-m-d');
        }
        return implode(', ', $parts);
    }

    /**
     * @param list<array<string, mixed>>|null $rows Advance rows for this cooperado, if preloaded.
     */
    public function atualizaAdiantamentos(?array $rows = null): self
    {
        $taxNumber = $this->getCooperado()->getTaxNumber();
        $rows ??= $this->getAdiantamentosParaCooperados([$taxNumber])[$taxNumber] ?? [];
        $this->values->setAdiantamento([]);
        foreach ($rows as $row) {
            $this->values->setAdiantamento(array_merge(
                $this->values->getAdiantamento(),
                [$row]
            ));
        }

        return $this;
    }

    /**
     * Batch-fetch paid advances for the relevant cooperados.
     *
     * @param list<string> $taxNumbers
     * @return array<string, list<array<string, mixed>>>
     */
    public function getAdiantamentosParaCooperados(array $taxNumbers): array
    {
        if (!$taxNumbers) {
            return [];
        }

        $select = $this->entityManager->getConnection()->createQueryBuilder();
        $select->select('i.amount')
            ->addSelect('i.document_number')
            ->addSelect('i.due_at')
            ->addSelect('i.tax_number')
            ->from('invoices', 'i')
            ->where("i.type = 'bill'")
            ->andWhere("JSON_UNQUOTE(JSON_EXTRACT(i.metadata, '$.status')) = 'paid'")
            ->andWhere($select->expr()->eq(
                'i.category_id',
                $select->createNamedParameter((int) getenv('AKAUNTING_ADIANTAMENTO_CATEGORY_ID'), ParameterType::INTEGER)
            ))
            ->andWhere($select->expr()->in(
                'i.tax_number',
                $select->createNamedParameter($taxNumbers, \Doctrine\DBAL\ArrayParameterType::STRING)
            ))
            ->andWhere($select->expr()->eq('i.archive', $select->createNamedParameter(0, ParameterType::INTEGER)))
            ->andWhere($select->expr()->eq(
                'i.transaction_of_month',
                $select->createNamedParameter($this->dates->getInicioProximoMes()->format('Y-m'))
            ));

        $byCooperado = [];
        foreach ($select->executeQuery()->fetchAllAssociative() as $row) {
            $byCooperado[(string) $row['tax_number']][] = $row;
        }

        return $byCooperado;
    }

    private function aplicaAdiantamentos(): self
    {
        foreach ($this->values->getAdiantamento() as $adiantamento) {
            $dueAt = new DateTime($adiantamento['due_at']);
            $this->setItem(
                itemId: $this->getItemId('desconto'),
                name: 'Adiantamento',
                description: sprintf('Número: %s, data: %s', $adiantamento['document_number'], $dueAt->format('Y-m-d')),
                price: abs($adiantamento['amount']) * -1,
                order: 20
            );
        }
        return $this;
    }
}
