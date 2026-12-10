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

namespace App\Service\Akaunting\Source;

use App\Entity\Producao\Transaction;
use DateTime;
use Doctrine\DBAL\ParameterType;
use Exception;
use App\Helper\MagicGetterSetterTrait;
use App\Provider\Akaunting\Dataset;
use App\Provider\Akaunting\FieldStudio;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use App\Service\Import\BatchPersistence;
use App\Service\Import\ExistingEntityIndex;
use App\Service\Import\FinancialMonthScope;
use App\Service\Import\AssociatedDocumentResolver;

/**
 * @method self setCategoryId(int $value)
 * @method int getCategoryId();
 * @method self setCompanyId(int $value)
 * @method int getCompanyId();
 * @method self setDate(DateTime $value)
 */
class Transactions
{
    use MagicGetterSetterTrait;
    private ?DateTime $date = null;
    private int $companyId;
    private ?int $categoryId = null;
    /** @var Transaction[] */
    private ?array $list = null;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
        private FieldStudio $fieldStudio,
        private Dataset $dataset,
        private BatchPersistence $batchPersistence,
        private ExistingEntityIndex $entityIndex,
        private AssociatedDocumentResolver $associatedDocumentResolver,
    ) {
        $this->companyId = (int) getenv('AKAUNTING_COMPANY_ID');
    }

    /**
     * @return Transaction[]
     */
    public function getList(): array
    {
        if ($this->list !== null) {
            return $this->list;
        }
        $this->logger->info('Baixando dados de transactions');
        $begin = (clone $this->getDate())->modify('first day of this month');
        $today = new DateTime('first day of this month');
        // The historical import intentionally covers subsequent receipts up to
        // today, but month-only comparisons caused cross-year ranges to reverse.
        $end = (clone ($begin <= $today ? $today : $begin))
            ->modify('last day of this month');

        $search = [];
        if ($this->getCategoryId()) {
            $search[] = 'category_id:' . $this->getCategoryId();
        }
        $search[] = 'paid_at>=' . $begin->format('Y-m-d');
        $search[] = 'paid_at<=' . $end->format('Y-m-d');
        $list = $this->dataset->list('/api/transactions', [
            'company_id' => $this->getCompanyId(),
            'search' => implode(' ', $search),
            'include_field_studio' => '1',
        ]);
        $list = new FinancialMonthScope()->complete(
            $this->dataset,
            $list,
            'transaction',
            $begin->format('Y-m'),
            $this->getCompanyId(),
            $this->getCategoryId()
        );
        $this->list = [];
        $existing = $this->entityIndex->byId($this->entityManager, Transaction::class, array_column($list, 'id'));
        // Always resolve the current source documents through bounded API
        // filters; a previously imported month must never change attribution.
        $linkedDocs = $this->associatedDocumentResolver->resolve($list, $this->getCompanyId());
        $structured = $this->fieldStudio->fromRecords('transaction', $list, $this->getCompanyId());
        foreach ($list as $row) {
            $linked = $linkedDocs[(int) ($row['document_id'] ?? 0)] ?? false;
            $transaction = $this->fromArray(
                $row,
                $existing[$row['id']] ?? new Transaction(),
                $linked,
                $structured[(int) $row['id']]
            );
            $this->list[] = $transaction;
        }
        $this->logger->info('Dados de transactions salvos com sucesso. Total: {total}', [
            'total' => count($this->list),
        ]);
        return $this->list;
    }

    public function fromArray(
        array $array,
        ?Transaction $existingTransaction = null,
        array|false|null $associatedDocument = null,
        ?array $structured = null,
    ): Transaction {
        $array = $this->getDataFromAssociatedDocument($array, $associatedDocument);
        $structured ??= $this->fieldStudio->fromRecords('transaction', [$array], $this->getCompanyId())[(int) $array['id']];
        $array = array_merge($array, $structured);
        $array = $this->defineTransactionOfMonth($array);
        $array = $this->defineCustomerReference($array);
        $array = $this->convertFields($array);
        $entity = $existingTransaction;
        if ($entity === null) {
            $entity = $this->entityManager->find(Transaction::class, $array['id']);
            if (!$entity instanceof Transaction) {
                $entity = new Transaction();
            }
        }
        $entity->fromArray($array);
        return $entity;
    }

    public function saveList(): self
    {
        $this->batchPersistence->save($this->entityManager, $this->getList());
        return $this;
    }

    public function saveRow(Transaction $invoice): self
    {
        $em = $this->entityManager;
        $em->persist($invoice);
        $em->flush();
        return $this;
    }

    public function setDate(DateTime $date): self
    {
        $this->date = clone $date;
        $this->list = null;
        return $this;
    }

    private function getDate(): DateTime
    {
        if (!$this->date instanceof DateTime) {
            throw new Exception('You need to set the start date of month that you want to get transactions');
        }
        return $this->date;
    }

    private function getDataFromAssociatedDocument(array $item, array|false|null $associatedDocument = null): array
    {
        if (empty($item['document_id'])) {
            return $item;
        }
        $row = $associatedDocument;
        if ($row === null) {
            // Standalone import still supports one-record lookup; bulk import
            // explicitly passes false for missing documents to avoid N+1.
            $qb = $this->entityManager->getConnection()->createQueryBuilder();
            $qb->select('i.id')
                ->addSelect('i.customer_reference')
                ->addSelect('i.metadata')
                ->from('invoices', 'i')
                ->where($qb->expr()->eq('i.id', $qb->createNamedParameter($item['document_id'], ParameterType::INTEGER)))
                ->andWhere('i.customer_reference IS NOT NULL');
            $row = $qb->executeQuery()->fetchAssociative();
        }
        if (!$row) {
            return $item;
        }
        if (!isset($row['field_values'])) {
            $metadata = json_decode((string) ($row['metadata'] ?? '{}'), true);
            $type = $metadata['type'] ?? null;
            if (!in_array($type, ['invoice', 'bill'], true)) {
                throw new \DomainException('Linked document type is unavailable for structured metadata.');
            }
            $id = (int) $item['document_id'];
            $row['field_values'] = $this->fieldStudio->fromRecords($type, [$metadata], $this->getCompanyId())[$id];
        }
        $item = array_merge($item, $row['field_values']);
        if (empty($item['customer_reference'])) {
            $item['customer_reference'] = $row['customer_reference'];
        }
        return $item;
    }

    private function defineTransactionOfMonth(array $row): array
    {
        if (!array_key_exists('transaction_of_month', $row)) {
            $date = $this->convertDate($row['paid_at']);
            $row['transaction_of_month'] = $date->format('Y-m');
        }
        return $row;
    }

    private function defineCustomerReference(array $row): array
    {
        if (!empty($row['customer_reference'])) {
            return $row;
        }
        if (!empty($row['customer'])) {
            $row['customer_reference'] = $row['customer'];
            if (!empty($row['sector'])) {
                $row['customer_reference'] = $row['customer_reference'] . '|' . strtolower($row['sector']);
            }
        } elseif (!empty($row['contact']['reference'])) {
            $row['customer_reference'] = $row['contact']['reference'];
        } elseif (!empty($row['contact']['tax_number'])) {
            $row['customer_reference'] = $row['contact']['tax_number'];
        } else {
            // Unknown customer identity is not the same as an internal
            // cooperative transaction. Keep it unresolved so categories
            // requiring a customer reference fail during reconciliation.
            $row['customer_reference'] = '';
        }
        return $row;
    }

    private function convertFields(array $row): array
    {
        // The single selector overrides the former boolean; old records keep their archived state.
        $decision = (string) ($row['production_treatment'] ?? '');
        $row['archive'] = $decision !== ''
            ? (int) ($decision === 'ignorar')
            : (int) (strtolower($row['archive'] ?? 'não') === 'sim');
        $row['category_id'] = $row['category_id'];
        $row['category_name'] = $row['category']['name'];
        $row['category_type'] = $row['category']['type'];
        // Akaunting permits standalone bank transactions without a contact.
        // Preserve the absence of an identity instead of inventing a contact.
        if (!array_key_exists('contact_id', $row)) {
            $row['contact_id'] = $row['contact']['id'] ?? null;
        }
        $row['contact_name'] = $row['contact']['name'] ?? null;
        $row['contact_reference'] = $row['contact']['reference'] ?? null;
        $row['contact_type'] = $row['contact']['type'] ?? null;
        $row['customer_reference'] = $row['customer_reference'];
        $row['metadata'] = $row;
        $row['nfse'] = !empty($row['nfse']) ? (int) $row['nfse'] : null;
        $row['tax_number'] = $row['contact']['tax_number'] ?? $row['customer_reference'];
        return $row;
    }

    private function convertDate(string $date): DateTime
    {
        $date = preg_replace('/-\d{2}:\d{2}$/', '', $date);
        $date = str_replace('T', ' ', $date);
        $date = DateTime::createFromFormat('Y-m-d H:i:s', $date);
        return $date;
    }
}
