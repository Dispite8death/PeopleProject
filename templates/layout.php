<?php
/**
 * Возвращает адрес собственного ресурса с версией содержимого.
 * @param string $relative Путь относительно public, начинающийся с /.
 * @return string Путь с параметром версии; секреты в URL не добавляются.
 */
$assetUrl = static function (string $relative): string {
    $file = dirname(__DIR__) . '/public' . $relative;
    $version = is_file($file) ? substr(hash_file('sha256', $file), 0, 16) : 'missing';
    return $relative . '?v=' . $version;
};
// Манифест содержит только путь и хеш собственной ESM-сборки.
$moduleEntry = '/assets/js/app.js';
$manifestPath = dirname(__DIR__) . '/public/assets/js/build-manifest.json';
$manifest = is_file($manifestPath) ? json_decode(file_get_contents($manifestPath), true) : null;
if (is_array($manifest) && preg_match('/^[a-f0-9]{16}$/D', $manifest['revision'] ?? '') === 1) {
    $candidate = '/assets/js/build/' . $manifest['revision'] . '/app.js';
    if (is_file(dirname(__DIR__) . '/public' . $candidate)) $moduleEntry = $candidate;
}
?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#245b4b">
  <meta name="app-config" content="<?= htmlspecialchars(json_encode($client), ENT_QUOTES, 'UTF-8') ?>">
  <title>ПОКЕМОН — университет вместе</title>
  <link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
  <link rel="stylesheet" href="<?= $assetUrl('/assets/css/app.css') ?>">
  <link rel="stylesheet" href="<?= $assetUrl('/assets/css/schedule.css') ?>">
  <link rel="stylesheet" href="<?= $assetUrl('/assets/css/email-queue.css') ?>">
  <link rel="stylesheet" href="<?= $assetUrl('/assets/css/participation-profiles.css') ?>">
  <script defer src="<?= $assetUrl('/assets/js/startup.js') ?>" data-app-src="<?= $assetUrl($moduleEntry) ?>"></script>
</head>
<body>
  <a class="skip-link" href="#main">К содержимому</a>
  <div id="app"><main class="initial-loading" aria-busy="true"><strong>ПОКЕМОН</strong><p>Готовим ваше рабочее пространство…</p></main></div>
  <div id="toast" class="toast" role="status" aria-live="polite" hidden></div>
  <dialog id="modal" aria-labelledby="dialog-title"></dialog>
  <noscript>Для работы платформы требуется JavaScript. Включите его в настройках браузера и обновите страницу.</noscript>
</body>
</html>
