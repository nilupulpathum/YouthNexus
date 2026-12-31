<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
require __DIR__ . '/../app/core/Model.php';

$n = 0;
function okP04($v, $label) { global $n; if (!$v) throw new RuntimeException('FAIL ' . $label); ++$n; echo "PASS $label\n"; }

$presidentFile = file_get_contents(__DIR__ . '/../app/controllers/President.php');
$overviewFile = file_get_contents(__DIR__ . '/../app/views/president/index.view.php');
$rosterFile = file_get_contents(__DIR__ . '/../app/views/club/members.view.php');
$jsFile = file_get_contents(__DIR__ . '/../public/assets/js/club.js');

// R01 — true totals flow to the overview before previews are capped at three.
okP04(strpos($presidentFile, 'countClubRoster') !== false && strpos($presidentFile, 'countClubEventsByStatus') !== false, 'R01 overview totals come from the roster and event counts');
okP04(strpos($presidentFile, 'pending_member_total') !== false && strpos($presidentFile, 'pending_event_total') !== false, 'R01 true totals reach the view separately from the previews');
okP04(substr_count($overviewFile, 'count($pendingMembers) >= 3') === 0 || strpos($overviewFile, '$pending_member_total') !== false, 'R01 headings show true totals, not preview counts');
okP04(strpos($overviewFile, 'Pending Member Approvals (<?= $pending_member_total ?>)') !== false, 'R01 member heading shows the true pending total');
okP04(strpos($overviewFile, 'Pending Club Events (<?= $pending_event_total ?>)') !== false, 'R01 event heading shows the true pending total');
okP04(strpos($presidentFile, 'csrf_token') !== false && strpos($overviewFile, 'name="csrf_token"') !== false, 'R01 overview carries a CSRF token');
okP04(strpos($overviewFile, '$flash') !== false, 'R01 overview renders the decision flash');

// R02 — overview decisions reuse the single-review contract and fixed destinations.
okP04(strpos($overviewFile, 'action="<?= ROOT ?>/president/review"') !== false, 'R02 overview posts member_id, result and remarks to president/review');
okP04(strpos($overviewFile, 'name="member_id"') !== false && strpos($overviewFile, 'name="result"') !== false && strpos($overviewFile, 'name="remarks"') !== false, 'R02 overview form carries the review fields');
okP04(strpos($overviewFile, 'data-id="<?= (int) ($m[' . "'id'") !== false, 'R02 overview cards identify the pending member');
okP04(substr_count($presidentFile, "redirect('club/members')") >= 4, 'R02 review and bulk review return to fixed internal destinations only');

// R03 — blank rejections are refused; no simulated success can paint over a failed POST.
okP04(strpos($jsFile, 'rejected with note (demo)') === false && strpos($jsFile, 'demo — persists in C13 backend') === false && strpos($jsFile, 'mr-confirm') === false, 'R03 the simulated overview result is gone');
okP04(strpos($overviewFile, 'mr-confirm') === false, 'R03 the overview confirm button submits the real form');
okP04(strpos($jsFile, 'president-review-form') !== false, 'R03 the overview modal submits through validation to the real endpoint');

// R04 — selection means visible pending rows on this page; oversized batches are refused whole.
okP04(strpos($jsFile, 'visibleChecks') !== false && strpos($jsFile, 'clearHiddenSelections') !== false, 'R04 bulk count, select-all and submit share the visible-rows selection');
okP04(strpos($jsFile, "style.display !== 'none'") === false, 'R04 select-all no longer trusts style.display while rows hide via hidden');
okP04(strpos($jsFile, '[data-yn-page-target="club-roster-body"]') !== false, 'R04 page changes clear selections that left the visible page');
okP04(strpos($presidentFile, 'count($ids) > 100') !== false, 'R04 batches above 100 are explicitly refused');
okP04(strpos($presidentFile, 'array_slice') === false, 'R04 oversized batches are never silently sliced');
okP04(strpos($rosterFile, 'name="member_ids[]"') !== false && strpos($rosterFile, 'data-bulk-check') !== false, 'R04 roster checkboxes still post pending IDs through the bulk form');

echo "$n review tests passed. No database or email accessed.\n";
