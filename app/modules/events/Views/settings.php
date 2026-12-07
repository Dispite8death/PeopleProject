<?php
/** @var array<string,mixed> $data settings без пароля, csrfToken, saveUrl, testUrl, operationKey?, basePath, links, errors?, message?. */
use PeopleProject\Events\Views\ViewText;
$settings = $data['settings'] ?? [];
$errors = $data['errors'] ?? [];
?>
<section class="pp-events" data-events-module data-base-path="<?= $e($data['basePath'] ?? '') ?>">
  <a class="pp-events__link" href="<?= $e(ViewText::url($data['links']['index'] ?? '')) ?>">К приглашениям</a>
  <h2>Внешний источник студентов</h2>
  <p>Параметры отдельного MySQL-подключения к таблице <code>lkstudent</code>. Пароль хранится только на сервере.</p>
  <p class="pp-events__notice" data-events-status role="status" <?= empty($data['message']) ? 'hidden' : '' ?>><?= $e($data['message'] ?? '') ?></p>
  <?php if ($errors): ?><ul class="pp-events__errors" data-events-errors role="alert"><?php foreach ($errors as $error): ?><li><?= $e($error) ?></li><?php endforeach; ?></ul><?php endif; ?>
  <form method="post" action="<?= $e(ViewText::url($data['saveUrl'] ?? '')) ?>" data-events-form>
    <input type="hidden" name="_csrf" value="<?= $e($data['csrfToken'] ?? '') ?>">
    <input type="hidden" name="operationKey" value="<?= $e($data['operationKey'] ?? '') ?>">
    <label class="pp-events__check"><input type="checkbox" name="enabled" value="1" <?= ($settings['enabled'] ?? false) ? 'checked' : '' ?>> Использовать внешний источник</label>
    <div class="pp-events__fields">
      <label>Сервер<input name="host" value="<?= $e($settings['host'] ?? '') ?>" autocomplete="off" maxlength="253" placeholder="Адрес, согласованный с администратором"></label>
      <label>Порт<input name="port" type="number" min="1" max="65535" value="<?= $e($settings['port'] ?? 3306) ?>" inputmode="numeric"></label>
      <label>Имя базы<input name="database" value="<?= $e($settings['database'] ?? '') ?>" autocomplete="off" maxlength="64"></label>
      <label>Пользователь<input name="username" value="<?= $e($settings['username'] ?? '') ?>" autocomplete="off" maxlength="128"></label>
      <label>Пароль<input name="password" type="password" value="" autocomplete="new-password" maxlength="4096"><small class="pp-events__hint"><?= ($settings['hasPassword'] ?? false) ? 'Пароль уже сохранён. Оставьте поле пустым, чтобы сохранить его.' : 'Сохранённого пароля пока нет.' ?></small></label>
    </div>
    <label class="pp-events__check"><input type="checkbox" name="clearPassword" value="1"> Удалить сохранённый пароль</label>
    <label class="pp-events__check"><input type="checkbox" name="tls" value="1" <?= ($settings['tls'] ?? true) ? 'checked' : '' ?>> Проверять защищённое TLS-соединение</label>
    <p class="pp-events__hint">Разрешённые адреса и доверенные сертификаты задаёт оператор сервера. При отказе политики подключения уточните разрешённый адрес у администратора.</p>
    <div class="pp-events__actions">
      <button class="pp-events__button" type="submit">Сохранить настройки</button>
      <button class="pp-events__button pp-events__button--secondary" type="submit" formaction="<?= $e(ViewText::url($data['testUrl'] ?? '')) ?>">Проверить подключение</button>
    </div>
    <p class="pp-events__hint">«Проверить» использует текущие поля формы, не сохраняет их и не включает источник. Изменение параметров собственной БД модуля выполняется отдельно.</p>
  </form>
</section>
