<?php

namespace App\Models;

use App\Core\Database;

class Period
{
    public static function allForClient(int $clientId): array
    {
        $adSpendSum = Entry::supportsAdsSpend() ? 'COALESCE(SUM(e.ad_spend_cents), 0)' : '0';
        $stmt = Database::connection()->prepare(
            'SELECT p.id, p.label, p.start_date, p.end_date, p.reference_month, p.created_at,
                    COALESCE(SUM(e.value_cents), 0) AS total_value_cents,
                    ' . $adSpendSum . ' AS total_ad_spend_cents,
                    COALESCE(SUM(e.orders_count), 0) AS total_orders
             FROM periods p
             LEFT JOIN entries e ON e.period_id = p.id
             WHERE p.client_id = :client_id
             GROUP BY p.id
             ORDER BY p.start_date DESC, p.id DESC'
        );
        $stmt->execute(['client_id' => $clientId]);

        return $stmt->fetchAll();
    }

    public static function find(int $id): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM periods WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $period = $stmt->fetch();

        return $period ?: null;
    }

    public static function create(int $clientId, ?string $label, string $startDate, string $endDate, string $referenceMonth, int $createdBy): int
    {
        $stmt = Database::connection()->prepare(
            'INSERT INTO periods (client_id, label, start_date, end_date, reference_month, created_by)
             VALUES (:client_id, :label, :start_date, :end_date, :reference_month, :created_by)'
        );
        $stmt->execute([
            'client_id' => $clientId,
            'label' => $label ?: null,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'reference_month' => $referenceMonth,
            'created_by' => $createdBy,
        ]);

        return (int) Database::connection()->lastInsertId();
    }

    public static function update(int $id, ?string $label, string $startDate, string $endDate, string $referenceMonth): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE periods SET label = :label, start_date = :start_date, end_date = :end_date, reference_month = :reference_month
             WHERE id = :id'
        );
        $stmt->execute([
            'label' => $label ?: null,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'reference_month' => $referenceMonth,
            'id' => $id,
        ]);
    }

    /**
     * Exclui o período e seus lançamentos (entries caem por ON DELETE CASCADE).
     * Antes de apagar, grava cada lançamento no entry_history como "delete" (com os
     * valores que existiam), pra a exclusão ficar auditável no Histórico.
     */
    public static function delete(int $id, int $changedBy): void
    {
        $pdo = Database::connection();
        $period = self::find($id);
        if ($period === null) {
            return;
        }

        $adsSupported = Entry::supportsAdsSpend();
        $historyAds = $adsSupported && EntryHistory::supportsAdsSpend();

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'SELECT id, client_marketplace_account_id, marketplace_id, value_cents, orders_count'
                . ($adsSupported ? ', ad_spend_cents' : '') . '
                 FROM entries WHERE period_id = :period_id'
            );
            $stmt->execute(['period_id' => $id]);

            foreach ($stmt->fetchAll() as $entry) {
                $hasValues = (int) $entry['value_cents'] !== 0 || (int) $entry['orders_count'] !== 0
                    || ($adsSupported && (int) $entry['ad_spend_cents'] !== 0);
                if (!$hasValues) {
                    continue;
                }

                $data = [
                    'entry_id' => (int) $entry['id'],
                    'period_id' => $id,
                    'client_id' => (int) $period['client_id'],
                    'client_marketplace_account_id' => $entry['client_marketplace_account_id'] !== null ? (int) $entry['client_marketplace_account_id'] : null,
                    'marketplace_id' => (int) $entry['marketplace_id'],
                    'action' => 'delete',
                    'old_value_cents' => (int) $entry['value_cents'],
                    'new_value_cents' => null,
                    'old_orders_count' => (int) $entry['orders_count'],
                    'new_orders_count' => null,
                    'changed_by' => $changedBy,
                ];
                if ($historyAds) {
                    $data['old_ad_spend_cents'] = (int) $entry['ad_spend_cents'];
                    $data['new_ad_spend_cents'] = null;
                }
                EntryHistory::record($pdo, $data);
            }

            $pdo->prepare('DELETE FROM periods WHERE id = :id')->execute(['id' => $id]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public static function suggestReferenceMonth(string $startDate): string
    {
        return substr($startDate, 0, 7);
    }
}
