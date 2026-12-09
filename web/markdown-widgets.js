import {appendInline} from './markdown-inline.js';

/** @param {string} tag Внутренний тег. @param {object} budget Общий лимит DOM. @param {?string} text Текст. @returns {Element|null} Без HTML. */
export function make(tag,budget,text = null) {
  if (--budget.nodes < 0) return null;
  const node = document.createElement(tag);
  if (text !== null) node.textContent = text;
  return node;
}

/**
 * Создаёт code/pre без изменения пробелов, HTML-символов и переводов строк.
 * @param {string} text Точное содержимое fence. @param {string} language Безопасная подпись.
 * @param {object} budget Общий лимит. @returns {Element|null} Копирование только по явному click.
 */
export function codeBlock(text,language,budget) {
  const wrapper = make('div',budget);
  const toolbar = make('div',budget);
  const label = make('span',budget,language || 'Код');
  const button = make('button',budget,'Скопировать');
  const pre = make('pre',budget);
  const code = make('code',budget,text);
  if (![wrapper,toolbar,label,button,pre,code].every(Boolean)) return null;
  wrapper.className = 'md-code'; toolbar.className = 'md-code-head';
  label.className = 'md-language'; button.className = 'md-copy'; button.type = 'button';
  button.addEventListener('click',async () => {
    try { await navigator.clipboard.writeText(text); button.textContent = 'Скопировано'; }
    catch { button.textContent = 'Выделите код вручную'; }
  });
  toolbar.append(label,button); pre.append(code); wrapper.append(toolbar,pre);
  return wrapper;
}

/** @param {string} line Строка Markdown. @returns {object|null} Отступ, тип списка и содержимое. */
export function listMarker(line) {
  const found = /^([ \t]*)([-+*]|\d{1,9}[.)])([ \t]+)([\s\S]*)$/.exec(line.replace(/\r$/,''));
  if (!found) return null;
  const indent = found[1].replace(/\t/g,'    ').length;
  return {indent,ordered:/\d/.test(found[2][0]),number:parseInt(found[2],10),text:found[4],
    contentIndent:indent + found[2].length + found[3].replace(/\t/g,'    ').length};
}

/** @param {string} line Строка. @param {number} count Количество пробелов. @returns {string} Снятый отступ с сохранением текста. */
function unindent(line,count) {
  let index = 0;
  let width = 0;
  while (index < line.length && width < count && /[ \t]/.test(line[index])) {
    width += line[index] === '\t' ? 4 : 1;
    index++;
  }
  return line.slice(index);
}

/**
 * Отрисовывает один список; вложенные блоки используют общий ограниченный парсер.
 * @returns {object} {node,next}; соседний блок не поглощается при изменении типа/отступа.
 */
export function listBlock(lines,start,budget,depth,render) {
  const first = listMarker(lines[start]);
  const node = make(first.ordered ? 'ol' : 'ul',budget);
  if (!node) return {node:null,next:start + 1};
  if (first.ordered && first.number !== 1) node.setAttribute('start',String(first.number));
  let cursor = start;
  while (cursor < lines.length && budget.nodes > 0) {
    const marker = listMarker(lines[cursor]);
    if (!marker || marker.indent !== first.indent || marker.ordered !== first.ordered) break;
    const content = [marker.text];
    cursor++;
    cursor = collectItem(lines,cursor,marker,content);
    const item = make('li',budget);
    if (!item) break;
    item.append(render(content,budget,depth + 1)); node.append(item);
  }
  return {node,next:cursor};
}

/** @returns {number} Индекс следующего элемента/блока; пустые строки остаются только внутри продолжающегося списка. */
function collectItem(lines,cursor,marker,content) {
  while (cursor < lines.length) {
    const line = lines[cursor];
    if (!line.trim()) {
      let after = cursor + 1;
      while (after < lines.length && !lines[after].trim()) after++;
      const next = listMarker(lines[after] || '');
      const indent = (/^[ \t]*/.exec(lines[after] || '')[0]).replace(/\t/g,'    ').length;
      if (next && next.indent === marker.indent) return after;
      if (after < lines.length && indent >= marker.contentIndent) { content.push(''); cursor = after; continue; }
      return after;
    }
    const indent = (/^[ \t]*/.exec(line)[0]).replace(/\t/g,'    ').length;
    if (indent < marker.contentIndent) break;
    content.push(unindent(line,marker.contentIndent)); cursor++;
  }
  return cursor;
}

/**
 * Делит табличную строку, сохраняя экранированные pipe и pipe внутри inline-code.
 * @returns {string[]} Не более100 колонок; остальные символы не интерпретируются как HTML.
 */
export function tableCells(line) {
  let value = line.replace(/\r$/,'').trim();
  if (value.startsWith('|')) value = value.slice(1);
  let escapes = 0;
  for (let index = value.length - 2; index >= 0 && value[index] === '\\'; index--) escapes++;
  if (value.endsWith('|') && escapes % 2 === 0) value = value.slice(0,-1);
  const cells = []; let text = ''; let code = 0;
  for (let index = 0; index < value.length; index++) {
    const character = value[index];
    if (character === '\\' && index + 1 < value.length) { text += character + value[++index]; continue; }
    if (character === '`') {
      let end = index + 1;
      while (value[end] === '`') end++;
      const length = end - index;
      if (!code) code = length; else if (code === length) code = 0;
      text += value.slice(index,end); index = end - 1; continue;
    }
    if (character === '|' && !code && cells.length < 99) { cells.push(text.trim()); text = ''; }
    else text += character;
  }
  cells.push(text.trim());
  return cells;
}

/** @param {string} header Заголовок. @param {string} separator Разделитель. @returns {boolean} Только настоящий GFM-подобный разделитель. */
export function isTable(header,separator) {
  if (!header.includes('|') || !separator) return false;
  const headings = tableCells(header);
  const columns = tableCells(separator);
  return headings.length === columns.length && columns.every(value => /^:?-{3,}:?$/.test(value));
}

/** @returns {object} Прокручиваемая таблица DOM и первый необработанный индекс. Число строк ограничивает общий budget. */
export function tableBlock(lines,start,budget,depth) {
  const wrapper = make('div',budget); const table = make('table',budget);
  const head = make('thead',budget); const body = make('tbody',budget);
  if (![wrapper,table,head,body].every(Boolean)) return {node:null,next:start + 2};
  wrapper.className = 'md-table-wrap';
  const headings = tableCells(lines[start]);
  head.append(tableRow(headings,headings.length,'th',budget,depth));
  let cursor = start + 2;
  while (cursor < lines.length && lines[cursor].trim() && lines[cursor].includes('|') && budget.nodes > headings.length + 2) {
    body.append(tableRow(tableCells(lines[cursor]),headings.length,'td',budget,depth)); cursor++;
  }
  table.append(head,body); wrapper.append(table);
  return {node:wrapper,next:cursor};
}

/** @returns {Element} Строка таблицы фиксированной ширины, без HTML и смешивания DOM со строками. */
function tableRow(cells,width,tag,budget,depth) {
  const row = make('tr',budget);
  if (!row) return document.createDocumentFragment();
  for (let index = 0; index < width && budget.nodes > 0; index++) {
    const cell = make(tag,budget);
    if (!cell) break;
    appendInline(cell,cells[index] || '',budget,depth + 1); row.append(cell);
  }
  return row;
}
