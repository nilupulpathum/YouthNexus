<?php
$issueEscape = static fn($v) => htmlspecialchars((string)($v ?? ''),ENT_QUOTES,'UTF-8');
?>
<section class="dw-panel ar-issue-panel" aria-label="Receipt issue history">
    <header class="dw-panel__header"><div><h2><?= !empty($allocationIssueUi) ? 'Incoming Receipt Issues' : 'Receipt issues' ?></h2><p>Resolve reported problems before confirming receipt.</p></div></header>
    <?php if (!$receiptIssues): ?>
      <?php if (!empty($allocationIssueUi)): $emptyTitle='No incoming receipt issues'; $emptyMessage='Reported issues with zonal transfers will appear here.'; $emptyVisible=true; $emptyClass='allocation-empty'; require __DIR__.'/../empty-state.view.php'; ?>
      <?php else: ?><div class="dw-panel__body"><p>No reported receipt issues.</p></div><?php endif; ?>
    <?php else: ?>
    <div class="dw-table-wrap"><table class="<?= !empty($allocationIssueUi) ? 'ft-table yn-table' : 'dw-table' ?>"><thead><tr><th>Reference</th><th>Division and zone</th><th>Issue</th><th>Status</th><th>Response and action</th></tr></thead><tbody>
    <?php foreach ($receiptIssues as $issue): ?><tr>
       <td><?= $issueEscape($issue->reference) ?><br><small>Issue #<?= (int)$issue->issue_id ?></small></td>
       <td><?= $issueEscape($issue->division_name) ?><br><?= $issueEscape($issue->zonal_name) ?></td>
       <td><?= $issueEscape($issue->reason) ?><br><small><?= $issueEscape($issue->opened_at) ?></small></td><td><?php if (!empty($allocationIssueUi)): ?><span class="ft-badge <?= $issue->status==='Resolved'?'ft-badge-green':($issue->status==='Open'?'ft-badge-red':'ft-badge-yellow') ?>"><?= $issueEscape($issue->status) ?></span><?php else: ?><?= $issueEscape($issue->status) ?><?php endif; ?></td>
       <td><?php if ($issue->sender_response): ?><p><strong>Sender:</strong> <?= $issueEscape($issue->sender_response) ?></p><?php endif; ?>
         <?php if ($issue->resolution): ?><p><strong>Resolution:</strong> <?= $issueEscape($issue->resolution) ?></p><?php endif; ?>
         <?php if (($issueSender && $issue->status==='Open') || (!$issueSender && $issue->status==='Responded')): ?>
         <form method="post" action="<?= ROOT ?>/<?= $issueEscape($issueRoute) ?>/<?= (int)$issue->issue_id ?>">
            <input type="hidden" name="csrf_token" value="<?= $issueEscape($issueToken) ?>">
            <label class="dw-field"><?= $issueSender ? 'Response and reference' : 'Resolution details' ?><textarea name="notes" rows="2" maxlength="500" required></textarea></label>
            <button class="dw-button dw-button--secondary" type="submit"><?= $issueSender ? 'Respond' : 'Resolve issue' ?></button>
         </form><?php endif; ?>
       </td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
</section>
