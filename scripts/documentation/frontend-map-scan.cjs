/** Статический Babel-сканер только собственных JS-исходников; код приложения не исполняется. */
const fs = require('fs');
const path = require('path');
const parser = require('@babel/parser');
const generate = require('@babel/generator').default;
const traverse = require('@babel/traverse').default;
const types = require('@babel/types');

/**
 * Обходит исходники с устойчивой сортировкой, исключая производный build.
 * @param {string} directory Корень исходных JS либо очередная вложенная директория.
 * @returns {string[]} Пути .js; читает только содержимое каталогов на диске.
 */
function files(directory) {
  return fs.readdirSync(directory, {withFileTypes: true}).flatMap(entry => {
    if (entry.name === 'build') return [];
    const file = path.join(directory, entry.name);
    if (entry.isDirectory()) return files(file);
    return entry.name.endsWith('.js') ? [file] : [];
  }).sort();
}

/**
 * Выбирает узел, к которому прикреплён комментарий объявления/экспорта.
 * @param {Object} nodePath Babel-путь функции.
 * @returns {Object} AST-узел комментария; файловые и сетевые операции отсутствуют.
 */
function docTarget(nodePath) {
  if (nodePath.parentPath.isExportNamedDeclaration()) return nodePath.parentPath.node;
  if (nodePath.parentPath.isVariableDeclarator()) {
    const declaration = nodePath.parentPath.parentPath;
    return declaration.parentPath.isExportNamedDeclaration() ? declaration.parentPath.node : declaration.node;
  }
  return nodePath.node;
}

/**
 * Находит собственное имя функции, метода или присвоенной переменной.
 * @param {Object} nodePath Babel-путь функции.
 * @returns {string|null} Имя либо null для безымянного callback; состояние не меняется.
 */
function fnName(nodePath) {
  return nodePath.node.id?.name || nodePath.node.key?.name || nodePath.node.key?.value
    || (nodePath.parentPath.isVariableDeclarator() ? nodePath.parentPath.node.id?.name : null);
}

/**
 * Находит ближайший именованный контейнер для квалификации символа.
 * @param {Object} nodePath Babel-путь функции/метода.
 * @returns {string|null} Имя класса, объекта или внешней функции; только чтение AST.
 */
function owner(nodePath) {
  for (let current = nodePath.parentPath; current; current = current.parentPath) {
    if (current.isClassDeclaration()) return current.node.id.name;
    if (current.isVariableDeclarator() && types.isObjectExpression(current.node.init)) return current.node.id.name;
    if (current.isFunction() && fnName(current)) return fnName(current);
  }
  return null;
}

/**
 * Извлекает JSDoc именованной функции без модульного комментария.
 * @param {Object} nodePath Babel-путь функции.
 * @returns {string} Исходный комментарий либо пустая строка; AST не изменяется.
 */
function docs(nodePath) {
  return (docTarget(nodePath).leadingComments || []).find(comment => comment.value.startsWith('*')
    && !comment.value.includes('@module') && comment.value.includes('@returns'))?.value || '';
}

/**
 * Убирает только оформительские звёздочки и крайние пробелы JSDoc.
 * @param {string} text Исходный текст комментария.
 * @returns {string} Текст для разбора тегов; побочных эффектов нет.
 */
function clean(text) {
  return text.replace(/^\s*\*\s?/gm, '').trim();
}

/**
 * Представляет вызываемое выражение в прежнем компактном формате каталога.
 * @param {Object} node Babel AST вызываемого выражения.
 * @returns {string} Имя/выражение вызова без комментариев; приложение не запускается.
 */
function callName(node) {
  return generate(node, {comments: false, compact: true}).code;
}

/**
 * Представляет параметры без изменения исходного runtime-кода.
 * @param {Object} node AST функции с params.
 * @returns {string[]} Сигнатуры параметров; только генерация текстового представления AST.
 */
function fnParameters(node) {
  return node.params.map(parameter => generate(parameter, {comments: false, compact: true}).code);
}

/**
 * Извлекает прямые вызовы, пропуская тела вложенных функций.
 * @param {Object} nodePath Babel-путь текущей функции.
 * @returns {string[]} Отсортированные уникальные вызовы; исходный AST не меняется.
 */
function directCalls(nodePath) {
  const calls = [];
  nodePath.traverse({
    Function(inner) {
      inner.skip();
    },
    CallExpression(call) {
      calls.push(callName(call.node.callee));
    },
    NewExpression(call) {
      calls.push('new ' + callName(call.node.callee));
    }
  });
  return [...new Set(calls)].sort();
}

/**
 * Разбирает документированные входы одной функции.
 * @param {string} documentation Очищенный JSDoc.
 * @returns {Object[]} Имена, типы и описания параметров; побочных эффектов нет.
 */
function documentedParameters(documentation) {
  const parameters = [];
  for (const line of documentation.split('\n')) {
    const match = line.match(/^@param \{(.*)\} (\S+) (.*)$/);
    if (match) parameters.push({name: match[2], type: match[1], description: match[3]});
  }
  return parameters;
}

/**
 * Добавляет размеры всех функций и контракт именованной функции в каталог.
 * @param {Object} nodePath Babel-путь найденной функции.
 * @param {string} file Путь исходника.
 * @param {Object[]} records Изменяемый список именованных символов.
 * @param {Object[]} allFunctions Изменяемый список размеров, включая callback.
 * @returns {void} Дополняет только переданные списки; БД/сеть и исходники не меняет.
 */
function describeFunction(nodePath, file, records, allFunctions) {
  const node = nodePath.node;
  const name = fnName(nodePath);
  const size = node.loc.end.line - node.loc.start.line + 1;
  allFunctions.push({file, line: node.loc.start.line, name: name || '(callback)', lines: size});
  if (!name) return;
  const documentation = clean(docs(nodePath));
  const purpose = documentation.split('\n').find(line => line && !line.startsWith('@')) || '';
  const returned = documentation.match(/^@returns \{(.*)\} (.*)$/m);
  const effects = [...documentation.matchAll(/^@remarks (.*)$/gm)].map(match => match[1]);
  records.push({
    symbol: name,
    qualifiedSymbol: owner(nodePath) ? owner(nodePath) + '.' + name : name,
    file,
    line: node.loc.start.line,
    endLine: node.loc.end.line,
    purpose,
    parameters: documentedParameters(documentation),
    signature: fnParameters(node),
    returnType: returned?.[1] || 'undocumented',
    returns: returned?.[2] || '',
    effects,
    calls: directCalls(nodePath),
    projectCalls: [],
    lines: size,
    async: Boolean(node.async),
    kind: node.kind || node.type
  });
}

/**
 * Добавляет один именованный экспорт в прежний формат карты модулей.
 * @param {Object} node AST ExportNamedDeclaration.
 * @param {Object[]} exports Изменяемый список экспортов данного файла.
 * @returns {void} Дополняет список, не изменяя AST и файлы.
 */
function namedExport(node, exports) {
  if (node.source) {
    exports.push({source: node.source.value, names: node.specifiers.map(item => item.exported.name)});
  } else if (node.declaration) {
    exports.push({names: node.declaration.declarations?.map(item => item.id.name)
      || [node.declaration.id?.name].filter(Boolean)});
  } else {
    exports.push({names: node.specifiers.map(item => item.exported.name)});
  }
}

/**
 * Статически читает один JS-файл, его импорты/экспорты и функции.
 * @param {string} file Путь исходника.
 * @param {string} source Общий корень JS.
 * @param {Object} purposes Статические пояснения отдельных файлов.
 * @param {Object[]} directories Пояснения каталогов по приоритету.
 * @param {Object} catalog Списки modules/records/allFunctions для дополнения.
 * @returns {void} Читает файл и дополняет каталог; исходник не исполняется/не меняется.
 */
function scanFile(file, source, purposes, directories, catalog) {
  const text = fs.readFileSync(file, 'utf8');
  const ast = parser.parse(text, {sourceType: 'unambiguous'});
  const relative = file.slice(source.length + 1);
  const imports = [];
  const exports = [];
  traverse(ast, {
    ImportDeclaration(nodePath) {
      imports.push({source: nodePath.node.source.value, names: nodePath.node.specifiers
        .map(item => ({local: item.local.name, imported: item.imported?.name || '*'}))});
    },
    ExportNamedDeclaration(nodePath) {
      namedExport(nodePath.node, exports);
    },
    ExportAllDeclaration(nodePath) {
      exports.push({source: nodePath.node.source.value, names: ['*']});
    },
    Function(nodePath) {
      describeFunction(nodePath, file, catalog.records, catalog.allFunctions);
    }
  });
  const group = directories.find(item => file.startsWith(item.directory + '/'));
  catalog.modules.push({file, purpose: purposes[relative] || group?.purpose || 'Собственный модуль интерфейса.',
    lines: text.trimEnd().split('\n').length, imports, exports});
}

/**
 * Собирает статический каталог и дополняет связи с именованными функциями проекта.
 * @param {string} source Корень собственных JS-исходников.
 * @param {Object} purposes Пояснения отдельных файлов.
 * @param {Object[]} directories Пояснения групп файлов.
 * @returns {Object} modules/records/allFunctions; только чтение исходников и AST, без сети/БД.
 */
function scanSources(source, purposes, directories) {
  const catalog = {records: [], modules: [], allFunctions: []};
  for (const file of files(source)) scanFile(file, source, purposes, directories, catalog);
  const names = new Set(catalog.records.map(item => item.symbol));
  for (const item of catalog.records) {
    item.projectCalls = item.calls.filter(call => names.has(call.split('.').at(-1).replace(/^new /, '')));
  }
  return catalog;
}

module.exports = {scanSources};
