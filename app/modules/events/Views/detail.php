<?php
/** @var array<string,mixed> $data invitation, responseUrl, operationKey, csrfToken, basePath, links, message?. */
use PeopleProject\Events\Views\ViewText;
$invitation = $data['invitation'] ?? [];
$request = $invitation['request'] ?? [];
$actions = array_values(array_intersect($invitation['allowedActions'] ?? [], ['accept', 'reserve', 'decline', 'withdraw']));
?>
<section class="pp-events" data-events-module data-base-path="<?= $e($data['basePath'] ?? '') ?>">
  <a class="pp-events__link" href="<?= $e(ViewText::url($data['links']['index'] ?? '')) ?>">К моим приглашениям</a>
  <div class="pp-events__heading"><h2><?= $e($request['title'] ?? '') ?></h2><span class="pp-events__badge"><?= $e(ViewText::state($invitation['state'] ?? null)) ?></span></div>
  <p class="pp-events__notice" data-events-status role="status" <?= empty($data['message']) ? 'hidden' : '' ?>><?= $e($data['message'] ?? '') ?></p>
  <p class="pp-events__description"><?= $e($request['description'] ?? '') ?></p>
  <dl class="pp-events__facts">
    <div><dt>Организатор</dt><dd><?= $e($request['authorName'] ?? '') ?: 'Не указан' ?></dd></div>
    <div><dt>Начало</dt><dd><?= $e(ViewText::date($request['startsAt'] ?? null, $data['timezone'] ?? 'Asia/Magadan')) ?></dd></div>
    <div><dt>Окончание</dt><dd><?= $e(ViewText::date($request['endsAt'] ?? null, $data['timezone'] ?? 'Asia/Magadan')) ?></dd></div>
    <div><dt>Место</dt><dd><?= $e($request['location'] ?? '') ?: 'Не указано' ?></dd></div>
    <div><dt>Участников</dt><dd><?= $e($request['participantCount'] ?? 0) ?><?= isset($request['limit']) ? ' из ' . $e($request['limit']) : '' ?></dd></div>
    <div><dt>В резерве</dt><dd><?= $e($request['reservedCount'] ?? 0) ?></dd></div>
    <?php if (($invitation['reservationPosition'] ?? null) !== null): ?><div><dt>Ваше место в резерве</dt><dd><?= $e($invitation['reservationPosition']) ?></dd></div><?php endif; ?>
  </dl>
  <?php if (in_array('reserve', $actions, true)): ?><p class="pp-events__notice">Основные места заняты. Вы можете встать в резерв: при освобождении места система повторно проверит условия и переведёт подходящего студента в участники.</p><?php endif; ?>
  <?php if (array_intersect($actions, ['decline', 'withdraw'])): ?><p class="pp-events__hint">После отказа или отмены участия повторно записаться на это мероприятие нельзя. Отмена участия доступна до его начала.</p><?php endif; ?>
  <?php if ($actions): ?>
    <form method="post" action="<?= $e(ViewText::url($data['responseUrl'] ?? '')) ?>" data-events-form>
      <input type="hidden" name="_csrf" value="<?= $e($data['csrfToken'] ?? '') ?>">
      <input type="hidden" name="operationKey" value="<?= $e($data['operationKey'] ?? '') ?>">
      <div class="pp-events__actions">
        <?php foreach ($actions as $action): ?><button class="pp-events__button" type="submit" name="action" value="<?= $e($action) ?>"><?= $e(ViewText::action($action)) ?></button><?php endforeach; ?>
      </div>
    </form>
  <?php else: ?><p class="pp-events__hint">Сейчас для этого приглашения нет доступных действий.</p><?php endif; ?>
</section>
