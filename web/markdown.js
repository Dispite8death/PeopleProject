import {appendInline} from './markdown-inline.js';
import {make,codeBlock,listMarker,listBlock,isTable,tableBlock} from './markdown-widgets.js';

const LIMIT = 200000;
const MAX_DEPTH = 8;

/**
 * Отрисовывает ограниченное подмножество Markdown в безопасный DocumentFragment.
 * @param {string} text Текст ответа, первые200000 символов; прочие типы считаются пустым текстом.
 * @returns {DocumentFragment} Только DOM/textContent; rawHTML не исполняется, картинки не загружаются.
 * Лимиты: глубина8, 10000 элементов и 2млн единиц inline-поиска. Сеть/хранилище не используются.
 */
export function renderMarkdown(text) {
  const input = typeof text === 'string' ? text : '';
  const value = input.slice(0,LIMIT);
  const budget = {nodes:10000,work:2000000,blocks:3000};
  const fragment = renderBlocks(value.split('\n'),budget,0);
  if (input.length > LIMIT) {
    const note = document.createElement('p');
    note.className = 'md-truncated';
    note.textContent = 'Длинный ответ сокращён до 200 000 символов.';
    fragment.append(note);
  }
  return fragment;
}

/** @param {string} line Строка, CR в конце не считается частью синтаксиса. @returns {object|null} Fence без изменения исходного кода. */
function fenceStart(line) {
  const match = /^ {0,3}(`{3,}|~{3,})/.exec(line);
  if (!match) return null;
  const info = line.slice(match[0].length).replace(/\r$/,'');
  if (match[1][0] === '`' && info.includes('`')) return null;
  return {character:match[1][0],length:match[1].length,language:info.trim().split(/\s/)[0].slice(0,40)};
}

/** @returns {boolean} Точное закрытие fence; произвольный хвост не завершает блок. */
function fenceEnd(line,fence) {
  const match = /^ {0,3}([`~]+)[ \t]*\r?$/.exec(line);
  return Boolean(match && match[1].length >= fence.length && [...match[1]].every(value => value === fence.character));
}

/** @returns {object} Code DOM и индекс после закрытия либо EOF. Последний newline сохраняется, если он был в исходнике. */
function fenced(lines,start,budget) {
  const fence = fenceStart(lines[start]);
  let cursor = start + 1;
  while (cursor < lines.length && !fenceEnd(lines[cursor],fence)) cursor++;
  let text = lines.slice(start + 1,cursor).join('\n');
  if (cursor < lines.length && cursor > start + 1) text += '\n';
  return {node:codeBlock(text,fence.language,budget),next:cursor < lines.length ? cursor + 1 : cursor};
}

/** @returns {boolean} Поддерживаемое начало отдельного блока; лишние HTML-конструкции остаются абзацем. */
function blockStart(lines,index) {
  const line = lines[index] || '';
  return !line.trim() || Boolean(fenceStart(line)) || /^ {0,3}#{1,6}[ \t]+/.test(line)
    || /^ {0,3}>/.test(line) || horizontal(line) || Boolean(listMarker(line))
    || isTable(line,lines[index + 1]);
}

/** @returns {boolean} Горизонтальная черта из трёх одинаковых знаков с допустимыми пробелами. */
function horizontal(line) {
  return /^ {0,3}(?:(?:\*[ \t]*){3,}|(?:-[ \t]*){3,}|(?:_[ \t]*){3,})\r?$/.test(line);
}

/** @returns {object} Цитата DOM; рекурсивность ограничена общим MAX_DEPTH. */
function quotation(lines,start,budget,depth) {
  const content = [];
  let cursor = start;
  while (cursor < lines.length && /^ {0,3}>/.test(lines[cursor])) {
    content.push(lines[cursor].replace(/^ {0,3}>[ \t]?/,'')); cursor++;
  }
  const quote = make('blockquote',budget);
  if (quote) quote.append(renderBlocks(content,budget,depth + 1));
  return {node:quote,next:cursor};
}

/** @returns {object} Абзац с мягкими переносами как текстом, а не принудительными HTML-разрывами. */
function paragraph(lines,start,budget,depth) {
  let cursor = start + 1;
  while (cursor < lines.length && !blockStart(lines,cursor)) cursor++;
  const node = make('p',budget);
  if (node) appendInline(node,lines.slice(start,cursor).join('\n'),budget,depth);
  return {node,next:cursor};
}

/** @returns {object} Один распознанный блок; не закрытые streaming-конструкции безопасно сохраняют текст. */
function readBlock(lines,index,budget,depth) {
  const line = lines[index];
  if (fenceStart(line)) return fenced(lines,index,budget);
  const heading = /^ {0,3}(#{1,6})[ \t]+(.*)\r?$/.exec(line);
  if (heading) {
    const node = make('h' + heading[1].length,budget);
    if (node) appendInline(node,heading[2].replace(/[ \t]+#+[ \t]*$/,''),budget,depth);
    return {node,next:index + 1};
  }
  if (horizontal(line)) return {node:make('hr',budget),next:index + 1};
  if (/^ {0,3}>/.test(line)) return quotation(lines,index,budget,depth);
  if (listMarker(line)) return listBlock(lines,index,budget,depth,renderBlocks);
  if (isTable(line,lines[index + 1])) return tableBlock(lines,index,budget,depth);
  return paragraph(lines,index,budget,depth);
}

/**
 * Разбирает строки итеративно; вложение ограничено, остаток при лимите становится одним текстовым узлом.
 * @param {string[]} lines Не HTML. @param {object} budget Общие nodes/work/blocks.
 * @param {number} depth Глубина цитат/списков. @returns {DocumentFragment} Никаких побочных действий.
 */
function renderBlocks(lines,budget,depth) {
  const fragment = document.createDocumentFragment();
  if (depth >= MAX_DEPTH) { fragment.append(document.createTextNode(lines.join('\n'))); return fragment; }
  let index = 0;
  while (index < lines.length) {
    if (--budget.blocks < 0 || budget.nodes < 10) {
      fragment.append(document.createTextNode(lines.slice(index).join('\n'))); break;
    }
    if (!lines[index].trim()) { index++; continue; }
    const block = readBlock(lines,index,budget,depth);
    if (block.node) fragment.append(block.node);
    index = Math.max(index + 1,block.next);
  }
  return fragment;
}
