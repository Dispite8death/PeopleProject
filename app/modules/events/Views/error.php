<?php
/** @var array<string,mixed> $data message?, errors?, error?, links, basePath; только безопасный текст ошибки контроллера. */
use PeopleProject\Events\Views\ViewText;
?>
<section class="pp-events" data-events-module data-base-path="<?= $e($data['basePath'] ?? '') ?>">
  <h2>Не удалось выполнить действие</h2>
  <p class="pp-events__notice" data-events-status role="alert"><?= $e($data['message'] ?? $data['error']['message'] ?? 'Обновите раздел и попробуйте ещё раз.') ?></p>
  <?php if (!empty($data['errors'])): ?><ul class="pp-events__errors"><?php foreach ($data['errors'] as $error): ?><li><?= $e($error) ?></li><?php endforeach; ?></ul><?php endif; ?>
  <?php if (!empty($data['links']['index'])): ?><a class="pp-events__button" href="<?= $e(ViewText::url($data['links']['index'])) ?>">К моим приглашениям</a><?php endif; ?>
</section>
