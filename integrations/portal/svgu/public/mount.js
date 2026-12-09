/**
 * Нативная страница ЛК загружается целиком; улучшение касается только собственного контейнера.
 * Файлы /assets/js/portal-events и scoped CSS поставляются из нашего public/assets, не из движка.
 * Обычный POST с CSRF остаётся рабочим без JavaScript; неизвестный lifecycle AJAX не предполагается.
 */
import {mount} from '/assets/js/portal-events/index.js';

for (const root of document.querySelectorAll('[data-events-module]')) {
  mount(root);
}
