<?php
/** @var array<string,mixed> $data invitations[], basePath, links, message?, errors?; только персональные приглашения. */
use PeopleProject\Events\Views\ViewText;
$invitations = is_array($data['invitations'] ?? null) ? $data['invitations'] : [];
?>
<section class="pp-events" data-events-module data-base-path="<?= $e($data['basePath'] ?? '') ?>">
  <div class="pp-events__heading">
    <div><h2>Мои приглашения</h2><p>Здесь показаны мероприятия, на которые вас персонально пригласили.</p></div>
    <?php if (!empty($data['links']['settings'])): ?>
      <a class="pp-events__link" href="<?= $e(ViewText::url($data['links']['settings'])) ?>">Настройки источника</a>
    <?php endif; ?>
  </div>
  <p class="pp-events__notice" data-events-status role="status" <?= empty($data['message']) ? 'hidden' : '' ?>><?= $e($data['message'] ?? '') ?></p>
  <?php if (!$invitations): ?>
    <div class="pp-events__empty"><h3>Приглашений пока нет</h3><p>Когда появится персональное приглашение, оно отобразится в этом разделе.</p></div>
  <?php else: ?>
    <div class="pp-events__list">
      <?php foreach ($invitations as $invitation): $request = $invitation['request'] ?? []; ?>
        <article class="pp-events__card">
          <div class="pp-events__heading"><h3><?= $e($request['title'] ?? '') ?></h3><span class="pp-events__badge"><?= $e(ViewText::state($invitation['state'] ?? null)) ?></span></div>
          <p class="pp-events__description"><?= $e($request['description'] ?? '') ?></p>
          <dl class="pp-events__facts">
            <div><dt>Организатор</dt><dd><?= $e($request['authorName'] ?? '') ?: 'Не указан' ?></dd></div>
            <div><dt>Начало</dt><dd><?= $e(ViewText::date($request['startsAt'] ?? null, $data['timezone'] ?? 'Asia/Magadan')) ?></dd></div>
            <div><dt>Место</dt><dd><?= $e($request['location'] ?? '') ?: 'Не указано' ?></dd></div>
          </dl>
          <a class="pp-events__button" href="<?= $e(ViewText::url($invitation['detailUrl'] ?? '')) ?>">Открыть приглашение</a>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>
