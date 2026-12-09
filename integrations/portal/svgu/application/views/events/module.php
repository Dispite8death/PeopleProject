<?php
declare(strict_types=1);

/** Только собственный fragment, подготовленный Renderer; общее меню/вход/сессия остаются движку. */
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<?php if (isset($eventsAssets['style'])): ?>
<link rel="stylesheet" href="<?= $escape($eventsAssets['style']) ?>">
<?php endif; ?>
<?= $eventsContent ?>
<?php if (isset($eventsAssets['script'])): ?>
<script type="module" src="<?= $escape($eventsAssets['script']) ?>"></script>
<?php endif; ?>
