<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
require __DIR__ . '/../app/core/DivisionalReportSnapshot.php';

function checkSnapshot(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}

try {
    $data = ['kpis' => [['label'=>'Events','value'=>4]], 'columns' => ['organiser'=>'Organiser','status'=>'Status'], 'rows' => [
        ['organiser'=>'Club A','status'=>'Completed'],
        ['organiser'=>'Club A','status'=>'Rejected'],
        ['organiser'=>'Club B','status'=>'PendingApproval'],
        ['organiser'=>'Division','status'=>'Cancelled'],
    ]];
    $json = json_encode($data, JSON_THROW_ON_ERROR);
    checkSnapshot(DivisionalReportSnapshot::same($json, $json), 'Identical data can reuse report identity');
    checkSnapshot(DivisionalReportSnapshot::same(json_encode($data, JSON_PRETTY_PRINT), $json), 'Whitespace does not create a duplicate');
    $changed = $data;
    $changed['rows'][0]['status'] = 'Approved';
    checkSnapshot(!DivisionalReportSnapshot::same($json, json_encode($changed)), 'Changed event state creates a new snapshot');
    checkSnapshot(!DivisionalReportSnapshot::same('', $json), 'Empty snapshot is not reused');
    checkSnapshot(!DivisionalReportSnapshot::same('invalid', $json), 'Invalid snapshot is not reused');

    $summary = DivisionalReportSnapshot::organiserSummary('Event Status Summary', $data);
    checkSnapshot(count($summary['rows']) === 3, 'One group per organiser');
    checkSnapshot(array_sum(array_column($summary['rows'], 'events')) === 4, 'All source event rows counted exactly once');
    checkSnapshot($summary['rows'][0]['completed'] === 1 && $summary['rows'][0]['rejected'] === 1, 'Status counts retained');
    checkSnapshot($summary['rows'][2]['other'] === 1, 'Cancellation counted in other status');
    $attendance = ['rows'=>[
        ['organiser'=>'Club A','recorded'=>10,'present'=>5],
        ['organiser'=>'Club A','recorded'=>90,'present'=>90],
        ['organiser'=>'Club B','recorded'=>0,'present'=>0],
    ]];
    $summary = DivisionalReportSnapshot::organiserSummary('Event Attendance Rate', $attendance);
    checkSnapshot($summary['rows'][0]['rate'] === '95%', 'Attendance uses weighted rate');
    checkSnapshot($summary['rows'][1]['rate'] === '—', 'No attendance is not misrepresented as zero percent');
    checkSnapshot(DivisionalReportSnapshot::organiserSummary('Financial Summary', $data) === null, 'Financial reporting unchanged');
    checkSnapshot(DivisionalReportSnapshot::organiserSummary('Event Status Summary', ['rows'=>[]])['rows'] === [], 'Empty event data supported');
    echo "13 report snapshot checks passed. No database accessed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
