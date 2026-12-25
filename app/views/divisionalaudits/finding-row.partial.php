<?php
// Only a read-only live appendix is displayed for the current completed revision.
$fid=(int)$r->review_id;$state=$followups[(int)$r->entry_id]??null;
$classification=ClubFinanceAuditRules::findingLabel($r,$logs,$revision);
$needsCorrection=$r->coordinator_status==='CorrectionRequired';
$followupText=$state['status']??($needsCorrection?'Correct audit observation first':($current?'Available after independent audit completion':'Historical snapshot'));
?>
<td class="dw-table__description ca-finding-entry"><strong><?= $e($r->snapshot->reference_no) ?></strong><small><?= $e($r->entry_type.' · '.$r->snapshot->date) ?></small><?= $e($r->snapshot->description) ?></td>
<td class="ca-finding-decision"><span class="dw-status dw-status--<?= $needsCorrection?'unreconciled':($r->coordinator_status==='Confirmed'?'completed':'pending') ?>"><?= $e($needsCorrection?'Correction required':ClubFinanceAuditRules::label($r->coordinator_status)) ?></span><span class="ca-finding-label"><?= $e($classification) ?></span></td>
<td class="ca-finding-values"><small>Ledger amount</small><span class="ca-money"><?= $money($r->ledger_amount) ?></span><small>Receipt amount</small><span class="ca-money"><?= $money($r->receipt_amount) ?></span></td>
<td class="ca-money <?= $r->review_status==='Mismatch'?'ca-difference':'' ?>"><?= $money(ClubFinanceAuditRules::difference($r->ledger_amount,$r->receipt_amount)) ?></td>
<td class="ca-finding-followup"><span><?= $e($followupText) ?></span><?php if($state&&!empty($state['link'])):?><small>Linked posting LDG-<?= str_pad((string)$state['link']['replacement_id'],4,'0',STR_PAD_LEFT) ?></small><?php endif;?><?php if($state&&!empty($state['decisions'])):?><small>See void request history in Follow-up.</small><?php endif;?></td>
<td><div class="ca-row-actions"><button type="button" class="dw-button <?= ($editable||$reviewing)&&!$stale?'dw-button--primary':'dw-button--secondary' ?>" data-modal-open="ca-entry-<?= $fid ?>"><?= $editable&&!$stale?'Review':($reviewing&&!$stale?'Inspect':'View') ?></button><?php if($state):?><button type="button" class="dw-button dw-button--secondary" data-modal-open="ca-finding-<?= $fid ?>">Follow-up</button><?php endif;?></div></td>
