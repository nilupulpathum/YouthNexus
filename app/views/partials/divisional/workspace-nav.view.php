<?php
// A route-backed tab strip: each page retains its original forms, scripts and guards.
$workspaceLinks = $workspaceLinks ?? [];
?>
<nav class="dv-tablist" aria-label="<?= htmlspecialchars($workspaceLabel, ENT_QUOTES, 'UTF-8') ?>" style="margin-bottom:16px;display:flex;flex-wrap:wrap;gap:8px;">
  <?php foreach ($workspaceLinks as $path => $label): $active = $workspaceActive === $path; ?>
    <a class="dv-tab<?= $active ? ' is-active active' : '' ?>" style="text-decoration:none;<?= $active ? 'border-bottom:2px solid currentColor;font-weight:700;' : '' ?>" href="<?= ROOT . '/' . $path ?>"<?= $active ? ' aria-current="page"' : '' ?>><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></a>
  <?php endforeach; ?>
</nav>
