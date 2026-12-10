<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

final class Version20261208020000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Preserve nullable contact identity in imported Akaunting transactions.';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('transactions');
        $table->getColumn('contact_id')->setNotnull(false);
        $table->getColumn('contact_name')->setNotnull(false);
    }

    public function down(Schema $schema): void
    {
        throw new IrreversibleMigration(
            'Imported transactions may have no contact. Restoring NOT NULL would lose valid source data.'
        );
    }
}
