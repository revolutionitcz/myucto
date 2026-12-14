<?php

declare(strict_types=1);

namespace MyInvoice\Service\WorkReport;

/** Starší klient bez nových klíčů nesmí při náhradě řádků smazat uložené hodnoty. */
final class StoredWorkReportItemColumns
{
    public static function carryOver(array $items, array $stored): array
    {
        $byId = [];
        foreach ($stored as $index => $row) $byId[(int) $row['id']] = $index;
        $matches = [];
        foreach ($items as $index => $item) {
            $id = $item['id'] ?? null;
            if (is_numeric($id) && (int) $id > 0) {
                if (isset($byId[(int) $id])) $matches[$index] = $byId[(int) $id];
            } elseif (isset($stored[$index]) && trim((string) ($item['description'] ?? '')) === trim((string) $stored[$index]['description'])) {
                $matches[$index] = $index;
            }
        }
        $claims = array_count_values($matches);
        foreach ($matches as $new => $old) {
            if ($claims[$old] !== 1) continue;
            foreach (WorkReportCustomFields::KEYS as $key) {
                if (!array_key_exists($key, $items[$new])) $items[$new][$key] = $stored[$old][$key] ?? null;
            }
        }
        return $items;
    }
}
