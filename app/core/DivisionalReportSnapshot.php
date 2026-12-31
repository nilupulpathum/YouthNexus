<?php

/** Format-independent comparison and aggregation of a saved divisional report. */
final class DivisionalReportSnapshot {
    public static function same(string $saved, string $current): bool {
        try {
            $a = json_decode($saved, true, 512, JSON_THROW_ON_ERROR);
            $b = json_decode($current, true, 512, JSON_THROW_ON_ERROR);
            return is_array($a) && isset($a['kpis'], $a['columns'], $a['rows']) && $a === $b;
        } catch (JsonException $e) {
            return false;
        }
    }

    /** Group the saved detail rows, not a new database query. */
    public static function organiserSummary(string $type, array $data): ?array {
        $attendance = $type === 'Event Attendance Rate';
        if (!$attendance && !in_array($type, ['Event Status Summary', 'Event Approval Summary'], true)) return null;
        $groups = [];
        foreach ($data['rows'] ?? [] as $row) {
            $name = (string) ($row['organiser'] ?? 'Division');
            if (!isset($groups[$name])) {
                $groups[$name] = ['organiser' => $name, 'events' => 0, 'approved' => 0, 'completed' => 0,
                    'pending' => 0, 'rejected' => 0, 'other' => 0, 'recorded' => 0, 'present' => 0];
            }
            $group = &$groups[$name];
            $group['events']++;
            if ($attendance) {
                $group['recorded'] += (int) ($row['recorded'] ?? 0);
                $group['present'] += (int) ($row['present'] ?? 0);
            } else {
                $key = match ($row['status'] ?? '') {
                    'Approved' => 'approved', 'Completed' => 'completed',
                    'PendingApproval' => 'pending', 'Rejected' => 'rejected', default => 'other',
                };
                $group[$key]++;
            }
            unset($group);
        }
        ksort($groups, SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($groups as &$group) {
            if ($attendance) {
                $group['rate'] = $group['recorded'] > 0
                    ? round($group['present'] * 100 / $group['recorded'], 1) . '%'
                    : '—';
            }
        }
        unset($group);
        $columns = $attendance
            ? ['organiser'=>'Organiser','events'=>'Events','recorded'=>'Recorded','present'=>'Present','rate'=>'Attendance rate']
            : ['organiser'=>'Organiser','events'=>'Events','approved'=>'Approved','completed'=>'Completed',
               'pending'=>'Pending approval','rejected'=>'Rejected','other'=>'Other statuses'];
        return ['kpis' => $data['kpis'] ?? [], 'columns' => $columns, 'rows' => array_values($groups),
            'basis' => $attendance
                ? 'Grouped by organiser name; attendance rate is present marks divided by recorded marks.'
                : 'Grouped by organiser name from the same report detail rows. Other statuses include all remaining event states.'];
    }
}
