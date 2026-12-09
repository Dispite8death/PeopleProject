/**
 * Статическая карта JS: запуск из корня проекта, Babel — только инструмент документации.
 * Нужны @babel/parser/generator/traverse/types через NODE_PATH либо системные пакеты.
 * Приложению npm install не требуется; исходники и приватные конфиги не исполняются.
 */
const fs = require('fs');
const {purposes, directories, chains, build} = require('./frontend-map-data.cjs');
const {scanSources} = require('./frontend-map-scan.cjs');

/**
 * Считает размеры и полноту комментариев по уже прочитанным исходникам.
 * @param {Object} catalog Массивы modules, records и allFunctions статического сканера.
 * @returns {Object} Проверки размеров/контрактов; БД, сеть и runtime не вызываются.
 */
function createAudit({modules, records, allFunctions}) {
  return {
    sourceFiles: modules.length,
    namedFunctions: records.length,
    allFunctions: allFunctions.length,
    maxFunctionLines: Math.max(...allFunctions.map(item => item.lines)),
    maxFileLines: Math.max(...modules.map(item => item.lines)),
    functionsOver54: allFunctions.filter(item => item.lines > 54),
    functionsOver42: allFunctions.filter(item => item.lines > 42),
    filesOver300: modules.filter(item => item.lines > 300).map(item => ({file: item.file, lines: item.lines})),
    undocumented: records.filter(item => !item.purpose || item.returnType === 'undocumented')
      .map(item => ({file: item.file, line: item.line, symbol: item.symbol})),
    runtimeThirdPartyDependencies: [],
    buildDependencies: []
  };
}

/**
 * Записывает безопасный публичный каталог в JSON с прежним порядком ключей.
 * @param {string} file Относительный путь документации внутри проекта.
 * @param {Object|Array} value Статические данные без реквизитов/результатов runtime.
 * @returns {void} Перезаписывает только указанный JSON и добавляет перевод строки.
 */
function writeJSON(file, value) {
  fs.writeFileSync(file, JSON.stringify(value, null, 2) + '\n');
}

const catalog = scanSources('public/assets/js', purposes, directories);
const native = scanSources('integrations/portal/svgu/public',
  {'mount.js': 'Монтирует только собственный контейнер в полной нативной странице ЛК.'}, directories);
for (const key of ['modules', 'records', 'allFunctions']) catalog[key].push(...native[key]);
const audit = createAudit(catalog);
const result = {
  version: 2,
  asOf: '2026-12-09',
  mvcEntry: 'public/assets/js/portal-events/index.js',
  hostEngineKnown: true,
  hostIdentityContractKnown: false,
  profile: 'sdo',
  description: 'Каталог MVC-среза и прежних собственных frontend-модулей и именованных функций с контрактами и прямыми вызовами. Прямой вызов через this или реестр может иметь несколько реализаций; цепочки ниже поясняют маршрутизацию.',
  entry: 'public/assets/js/app.js',
  directories,
  chains,
  build,
  audit,
  modules: catalog.modules,
  symbols: catalog.records
};

fs.mkdirSync('docs/sdo', {recursive: true});
writeJSON('docs/sdo/frontend-map.json', result);
writeJSON('docs/sdo/frontend-symbols.json', catalog.records);
writeJSON('docs/sdo/frontend-audit.json', audit);
console.log(JSON.stringify(audit, null, 2));
