<?php
/** Pure rules shared by the quantity-only inspection model and its tests. */
final class QuantityInspectionRules
{
    public static function quantity($value): int
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/^(0|[1-9][0-9]{0,9})$/D', (string) $value)
            || (float) $value > 2147483647) {
            throw new InvalidArgumentException('Enter a whole number between 0 and 2147483647.');
        }
        return (int) $value;
    }

    public static function id($value): int
    {
        $id = self::quantity($value);
        if ($id < 1) throw new InvalidArgumentException('Invalid record identifier.');
        return $id;
    }

    public static function notes($value): ?string
    {
        if ($value === null) return null;
        if (!is_string($value) || !preg_match('//u', $value) || preg_match_all('/./us', $value) > 1000) {
            throw new InvalidArgumentException('Additional notes must be valid text of at most 1000 characters.');
        }
        $value = trim($value);
        return $value === '' ? null : $value;
    }

    public static function shortage(int $book, int $physical): int {
        return max(0, $book - $physical);
    }

    public static function remaining(int $book, int $physical, int $distributed): int
    {
        $shortage = self::shortage($book, $physical);
        if ($distributed < 0 || $distributed > $shortage) throw new RuntimeException('Invalid replenishment history.');
        return $shortage - $distributed;
    }

    public static function supply(int $remaining, int $available): int {
        return min(max(0, $remaining), max(0, $available));
    }

    public static function status(int $remaining, int $distributed): string
    {
        return $remaining === 0 ? 'Completed' : ($distributed > 0 ? 'PartiallyDistributed' : 'AwaitingDistribution');
    }

    public static function label(string $status): string
    {
        return ['AwaitingDistribution' => 'Awaiting Distribution', 'PartiallyDistributed' => 'Partially Distributed'][$status] ?? $status;
    }

    public static function date($value): string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) throw new InvalidArgumentException('Enter a valid inspection date.');
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$d || $d->format('Y-m-d') !== $value || $value < '1000-01-01' || $value > date('Y-m-d')) throw new InvalidArgumentException('Inspection date must be a valid date no later than today.');
        return $value;
    }
    /** Compare exact stock identities and revisions, not just quantities (detect change-and-return). */
    public static function sameInventory(array $snapshot, array $live): bool
    {
        $map = static function (array $rows): array {
            $out = [];
            foreach ($rows as $r) $out[(int) $r->catalog_item_id] = [(int) $r->stock_id, (int)($r->book_quantity ?? $r->quantity), (string)($r->stock_revision ?? $r->inspection_revision)];
            ksort($out);
            return $out;
        };
        return $map($snapshot) === $map($live);
    }
}
