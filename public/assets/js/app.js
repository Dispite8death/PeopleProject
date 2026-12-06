/**
 * Собственный модуль интерфейса без сторонних runtime-зависимостей.
 * @module app.js
 */

// Порядок импортов регистрирует функции до создания менеджеров и подписок.
import './application/shell.js';
import './application/pages/requests.js';
import './application/pages/detail.js';
import './application/pages/admin.js';
import './application/pages/profile.js';
import './application/pages/feedback.js';
import './application/data.js';
import './application/forms/request.js';
import './application/auth.js';
import './application/errors.js';
import { application } from './application/context.js';
import { configureManagers } from './application/managers.js';
import { installEvents } from './application/events/install.js';
configureManagers();
installEvents();
void application.initialize();
