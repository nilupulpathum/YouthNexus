<?php

/** Compact display/export projection only. Never modifies a saved snapshot or accounting rules. */
final class DivisionalAssetReportPresentation {
    public static function compact(array $data): array {
        if (($data['asset_reporting_version'] ?? null) !== 1) return $data;

        $columns = [
            'reference' => 'Reference', 'date' => 'Transfer date', 'club' => 'Club',
            'item' => 'Asset / category', 'unit' => 'Unit', 'quantity' => 'Dispatched / recorded',
            'received' => 'Verified receipt', 'outstanding' => 'Outstanding',
            'restored' => 'Restored', 'status' => 'Status',
        ];
        $rows = [];
        foreach ($data['rows'] as $row) {
            if (in_array($row['reference'], ['MANAGED TOTAL', 'BREAKDOWN'], true)) continue;
            $rows[] = array_intersect_key($row, $columns);
        }
        // Keep the original report's record counts and status distinctions. No mixed-unit totals.
        $counts = array_column($data['kpis'], 'value', 'label');
        $data['kpis'] = [
            ['label' => 'Transfers', 'value' => count($rows)],
            ['label' => 'Outstanding transfers', 'value' => $counts['Outstanding transfers'] ?? 0],
            ['label' => 'Legacy transfers', 'value' => $counts['Legacy transfers'] ?? 0],
            ['label' => 'Needs review', 'value' => $counts['Histories to review'] ?? $counts['Needs review'] ?? 0],
        ];
        $data['columns'] = $columns;
        $data['rows'] = $rows;
        $data['detail_count'] = count($rows);
        $data['basis'] = 'Transfers selected by transfer date; status as recorded when the report was generated. Restored means cancelled stock returned to the division. A dash indicates an unverified quantity; legacy or inconsistent records show recorded quantities only.';
        $data['compact_asset_presentation'] = true;
        return $data;
    }
}
