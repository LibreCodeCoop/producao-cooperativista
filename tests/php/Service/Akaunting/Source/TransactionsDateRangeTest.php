<?php

declare(strict_types=1);

namespace App\Tests\Service\Akaunting\Source;

use App\Provider\Akaunting\Dataset;
use App\Provider\Akaunting\FieldStudio;
use App\Service\Akaunting\Source\Transactions;
use App\Service\Import\BatchPersistence;
use App\Service\Import\ExistingEntityIndex;
use App\Service\Import\AssociatedDocumentResolver;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class TransactionsDateRangeTest extends TestCase
{
    public function testPastMonthUsesYearAwareRangeThroughCurrentMonth(): void
    {
        $selected = new DateTime('first day of -1 year');
        $expectedFrom = $selected->format('Y-m-01');
        $expectedTo = new DateTime('last day of this month')->format('Y-m-d');
        $original = $selected->format('Y-m-d');

        $dataset = $this->createMock(Dataset::class);
        $dataset->expects($this->once())->method('list')
            ->willReturnCallback(static function (string $endpoint, array $query) use ($expectedFrom, $expectedTo): array {
                self::assertSame('/api/transactions', $endpoint);
                self::assertStringContainsString('paid_at>=' . $expectedFrom, $query['search']);
                self::assertStringContainsString('paid_at<=' . $expectedTo, $query['search']);
                return [];
            });
        $dataset->expects($this->once())->method('recordIds')->willReturn([]);
        $source = $this->source($dataset);
        $source->setCompanyId(1)->setDate($selected);
        self::assertSame([], $source->getList());
        self::assertSame($original, $selected->format('Y-m-d'));
    }

    public function testFutureMonthNeverFetchesPastCurrentMonth(): void
    {
        $selected = new DateTime('first day of +1 year');
        $expectedTo = (clone $selected)->modify('last day of this month')->format('Y-m-d');
        $dataset = $this->createMock(Dataset::class);
        $dataset->expects($this->once())->method('list')->willReturnCallback(
            static function (string $endpoint, array $query) use ($expectedTo): array {
                self::assertStringContainsString('paid_at<=' . $expectedTo, $query['search']);
                return [];
            }
        );

        $dataset->expects($this->once())->method('recordIds')->willReturn([]);
        $source = $this->source($dataset);
        $source->setCompanyId(1)->setDate($selected);
        self::assertSame([], $source->getList());
    }

    public function testTwoPaymentsForOneHistoricalDocumentUseOneBatchAndCorrectMonth(): void
    {
        $dataset = $this->createMock(Dataset::class);
        $dataset->expects($this->exactly(2))->method('list')->willReturnCallback(
            static function (string $endpoint, array $query): array {
                if ($endpoint === '/api/transactions') {
                    return array_map(static fn (int $id): array => [
                        'id' => $id,
                        'document_id' => 73,
                        'paid_at' => '2026-05-12T09:00:00-03:00',
                        'amount' => 50.0,
                        'type' => 'income',
                        'currency_code' => 'BRL',
                        'reference' => '',
                        'contact' => [
                            'id' => 9,
                            'reference' => null,
                            'name' => 'Cliente',
                            'type' => 'customer',
                            'tax_number' => '12345678000190',
                        ],
                        'category_id' => 20,
                        'category' => ['name' => 'Serviço', 'type' => 'income'],
                        'customer_reference' => null,
                        'description' => '',
                        'archive' => 'não',
                        'discount_percentage' => null,
                        'nfse' => null,
                    ], [11, 12]);
                }
                self::assertSame('/api/documents', $endpoint);
                self::assertSame('type:invoice id:73', $query['search']);
                return [[
                    'id' => 73,
                    'type' => 'invoice',
                    'company_id' => 1,
                    'notes' => "Transação do mês: 2026-12\nCNPJ cliente: 12345678000190",
                    'contact' => ['reference' => null, 'tax_number' => '12345678000190'],
                ]];
            }
        );

        $repository = $this->getMockBuilder(\Doctrine\ORM\EntityRepository::class)
            ->disableOriginalConstructor()->getMock();
        $repository->expects($this->once())->method('findBy')->willReturn([]);
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->expects($this->once())->method('getRepository')->willReturn($repository);

        $studio = $this->createStub(FieldStudio::class);
        $studio->method('fromRecords')->willReturnCallback(static function (string $type, array $records): array {
            $out = [];
            foreach ($records as $record) {
                $id = (int) $record['id'];
                $out[$id] = $type === 'invoice'
                    ? ['transaction_of_month' => '2026-04', 'customer' => '12345678000190']
                    : [];
            }
            return $out;
        });
        $dataset->expects($this->once())->method('recordIds')->willReturn([]);
        $source = new Transactions(
            $manager,
            new NullLogger(),
            $studio,
            $dataset,
            new BatchPersistence(),
            new ExistingEntityIndex(),
            new AssociatedDocumentResolver($dataset, $studio),
        );
        $source->setCompanyId(1)->setDate(new DateTime('2026-05-01'));
        $payments = $source->getList();
        self::assertCount(2, $payments);
        foreach ($payments as $payment) {
            self::assertSame('12345678000190', $payment->getCustomerReference());
            self::assertSame('2026-04', $payment->getTransactionOfMonth());
            self::assertSame(9, $payment->getContactId());
        }
    }

    public function testUnidentifiedPaymentDoesNotUseTheCooperativeAsCustomer(): void
    {
        $source = $this->source($this->createStub(Dataset::class));
        $payment = $source->fromArray([
            'id' => 901,
            'paid_at' => '2026-08-12T12:00:00-03:00',
            'document_id' => null,
            'amount' => 123.45,
            'type' => 'income',
            'currency_code' => 'BRL',
            'contact' => [
                'id' => 8,
                'reference' => null,
                'name' => 'Cliente sem identificador',
                'type' => 'customer',
                'tax_number' => null,
            ],
            'category_id' => 20,
            'category' => ['name' => 'Servico', 'type' => 'income'],
            'customer_reference' => null,
            'description' => '',
            'archive' => 'nao',
            'discount_percentage' => null,
            'nfse' => null,
        ], new \App\Entity\Producao\Transaction(), false);
        self::assertSame('', $payment->getCustomerReference());
    }

    public function testExpenseWithoutContactRetainsNullIdentityAndAmount(): void
    {
        $source = $this->source($this->createStub(Dataset::class));
        $payment = $source->fromArray([
            'id' => 902,
            'paid_at' => '2026-08-12T12:00:00-03:00',
            'document_id' => null,
            'amount' => 123.45,
            'type' => 'expense',
            'currency_code' => 'BRL',
            'contact_id' => null,
            'contact' => ['name' => null, 'reference' => null, 'type' => null, 'tax_number' => null],
            'category_id' => 20,
            'category' => ['name' => 'General expense', 'type' => 'expense'],
        ], new \App\Entity\Producao\Transaction(), false, []);
        self::assertNull($payment->getContactId());
        self::assertNull($payment->getContactName());
        self::assertSame('', $payment->getCustomerReference());
        self::assertSame(123.45, $payment->getAmount());
        self::assertSame('expense', $payment->getType());
        self::assertSame('2026-08', $payment->getTransactionOfMonth());
        self::assertSame(0, $payment->getArchive());
    }

    private function source(Dataset $dataset): Transactions
    {
        $studio = $this->createStub(FieldStudio::class);
        $studio->method('fromRecords')->willReturnCallback(static function (string $type, array $records): array {
            $out = [];
            foreach ($records as $record) {
                $id = (int) $record['id'];
                $out[$id] = [];
            }
            return $out;
        });
        return new Transactions(
            $this->createStub(EntityManagerInterface::class),
            new NullLogger(),
            $studio,
            $dataset,
            new BatchPersistence(),
            new ExistingEntityIndex(),
            new AssociatedDocumentResolver($dataset, $studio),
        );
    }
}
