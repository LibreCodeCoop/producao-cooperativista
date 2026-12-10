<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace App\Service\Akaunting\Document;

use App\Service\Calculation\DecimalAllocation;
use DomainException;

/** Preserve the reserve's individual competence lines when settling it. */
final class AnnualFrraSettlement
{
    private const string COMPENSATION_NAME = 'FRRA — Compensação de exercícios anteriores';

    /** @param array<string, mixed> $item */
    public static function isReserve(array $item, int $frraItemId): bool
    {
        return (int) ($item['item_id'] ?? 0) === $frraItemId
            && ($item['name'] ?? null) === 'FRRA';
    }

    /** @param array<string, mixed> $item */
    public static function isCompensation(array $item): bool
    {
        return ($item['name'] ?? null) === self::COMPENSATION_NAME
            && (int) ($item['item_id'] ?? 0) > 0;
    }

    /**
     * @param list<array<string, mixed>> $source
     * @return array{items:list<array<string,mixed>>,cents:int}
     */
    public static function prepare(array $source, int $frraItemId, string $competence, float $current): array
    {
        $description = 'Referente ao ano/mês: ' . $competence;
        $items = [];
        $seen = [];
        $cents = 0;
        $currentCents = DecimalAllocation::cents($current);
        foreach ($source as $item) {
            $reserve = self::isReserve($item, $frraItemId);
            $compensation = self::isCompensation($item);
            if (!$reserve && !$compensation) {
                continue;
            }
            $amount = DecimalAllocation::cents($item['total']);
            $label = trim((string) ($item['description'] ?? ''));
            if ($label === '' || ($reserve && ($amount < 0 || !preg_match(
                '/^Referente ao ano\\/mês:\\s*20\\d{2}-(0[1-9]|1[0-2])(?:$|\\. Complemento de FRRA)/u',
                $label,
            ))) || ($compensation && $amount >= 0)) {
                throw new DomainException('Item de FRRA sem identificação ou com sinal inválido.');
            }
            if ($reserve) {
                $label = preg_replace('/^Referente ao ano\/mês:\s*/u', 'Referente ao ano/mês: ', $label) ?? $label;
            }
            $key = ($reserve ? 'reserve:' : 'compensation:') . $label;
            if (isset($seen[$key])) {
                throw new DomainException('Itens de FRRA duplicados; confira a competência antes de fechar.');
            }
            $seen[$key] = true;
            if ($reserve && $label === $description) {
                if ($currentCents === 0 && $amount !== 0) {
                    throw new DomainException('A reserva da competência mudou para zero; confira o documento.');
                }
                $amount = $currentCents;
            }
            $items[] = [
                ...$item,
                'description' => $label,
                'quantity' => $amount < 0 ? -1 : 1,
                'price' => DecimalAllocation::amount(abs($amount)),
                'total' => DecimalAllocation::amount($amount),
            ];
            $cents += $amount;
        }
        if (!isset($seen['reserve:' . $description]) && $currentCents > 0) {
            $items[] = [
                'item_id' => $frraItemId,
                'name' => 'FRRA',
                'description' => $description,
                'quantity' => 1,
                'price' => DecimalAllocation::amount($currentCents),
                'total' => DecimalAllocation::amount($currentCents),
            ];
            $cents += $currentCents;
        }
        return ['items' => $items, 'cents' => $cents];
    }

    /** @param list<array<string,mixed>> $items */
    public static function revision(array $items): string
    {
        $rows = array_map(static fn (array $item): array => [
            (int) ($item['item_id'] ?? 0),
            (string) ($item['name'] ?? ''),
            (string) ($item['description'] ?? ''),
            DecimalAllocation::cents($item['total']),
        ], $items);
        sort($rows);
        return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    }
}
