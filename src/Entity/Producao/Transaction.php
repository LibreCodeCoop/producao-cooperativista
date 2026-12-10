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

namespace App\Entity\Producao;

use App\Helper\EntityArrayMapperTrait;
use App\Helper\MagicGetterSetterTrait;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Table(name: 'transactions')]
#[ORM\Entity]
class Transaction
{
    use MagicGetterSetterTrait;
    use EntityArrayMapperTrait;
    #[ORM\Id]
    #[ORM\Column(insertable: true, options: ['unsigned' => true])]
    private int $id;
    #[ORM\Column(length: 50)]
    private string $type;
    #[ORM\Column]
    private \DateTime $paidAt;
    #[ORM\Column(length: 100)]
    private string $transactionOfMonth;
    #[ORM\Column]
    private float $amount;
    #[ORM\Column(nullable: true)]
    private ?float $discountPercentage = null;
    #[ORM\Column(length: 14)]
    private string $currencyCode;
    #[ORM\Column(nullable: true, length: 255)]
    private ?string $reference = null;
    #[ORM\Column(nullable: true, type: Types::BIGINT, options: ['unsigned' => true])]
    private ?string $nfse = null;
    #[ORM\Column(nullable: true, length: 100)]
    private ?string $taxNumber = null;
    #[ORM\Column(nullable: true, length: 255)]
    private ?string $customerReference = null;
    #[ORM\Column(nullable: true, type: Types::BIGINT)]
    private ?int $contactId = null;
    #[ORM\Column(nullable: true, length: 255)]
    private ?string $contactReference = null;
    #[ORM\Column(nullable: true)]
    private ?string $contactName = null;
    #[ORM\Column(nullable: true)]
    private ?string $contactType = null;
    #[ORM\Column(type: Types::BIGINT)]
    private int $categoryId;
    #[ORM\Column]
    private string $categoryName;
    #[ORM\Column]
    private string $categoryType;
    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])]
    private int $archive = 0;
    #[ORM\Column(type: Types::JSON)]
    private array $metadata;
}
