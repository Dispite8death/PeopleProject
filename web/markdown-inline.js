const CONTROL = /[\s\\\u0000-\u001f\u007f]/u;
const PUNCTUATION = /[!"#$%&'()*+,\-./:;<=>?@[\]\\^_`{|}~]/;

/**
 * Проверяет href без HTML-декодирования или сетевого обращения.
 * @param {string} value Явный http(s), относительный путь или hash; null и прочее отклоняются.
 * @returns {string|null} Исходный безопасный адрес либо null; запрещённые схемы остаются текстом.
 */
export function safeHref(value) {
  if (typeof value !== 'string' || !value || value.length > 4096 || CONTROL.test(value)) return null;
  let decoded = value;
  for (let round = 0; round < 3; round++) {
    try { const next = decodeURIComponent(decoded); if (next === decoded) break; decoded = next; }
    catch { break; }
  }
  if (/[\\\u0000-\u001f\u007f]/u.test(decoded) || decoded.startsWith('//')) return null;
  const scheme = /^([a-z][a-z0-9+.-]*):/i.exec(decoded);
  if (scheme && !/^https?:$/i.test(scheme[0])) return null;
  if (/^https?:\/\//i.test(value)) {
    try { const url = new URL(value); return url.hostname && !url.username && !url.password ? value : null; }
    catch { return null; }
  }
  if (scheme || value.startsWith('//') || /[:<>]/.test(decoded) || /&(?:#\d+|#x[\da-f]+|colon);/i.test(decoded)) return null;
  return value;
}

/** @param {string} tag Разрешённый внутренний тег. @param {object} budget Общий лимит узлов. @returns {Element|null} Без HTML. */
function element(tag,budget) {
  if (--budget.nodes < 0) return null;
  return document.createElement(tag);
}

/** @param {string} source Исходный текст. @param {number} at Индекс. @returns {number} Длина серии одинаковых символов. */
function runLength(source,at) {
  let end = at + 1;
  while (end < source.length && source[end] === source[at]) end++;
  return end - at;
}

/**
 * Ищет точный закрывающий разделитель с общим ограничением объёма поиска.
 * @returns {number} Индекс либо -1; соседние серии другой длины и экранированные знаки пропускаются.
 */
function closing(source,marker,from,budget) {
  let position = from;
  while (position < source.length && budget.work > 0) {
    const index = source.indexOf(marker,position);
    budget.work -= index < 0 ? source.length - position : index - position + marker.length;
    if (index < 0) return -1;
    let escapes = 0;
    for (let cursor = index - 1; cursor >= 0 && source[cursor] === '\\'; cursor--) escapes++;
    const length = runLength(source,index);
    budget.work -= length;
    const exact = source[index - 1] !== marker[0] && length === marker.length;
    if (exact && escapes % 2 === 0 && (marker[0] === '`' || !/\s/.test(source[index - 1] || ''))) return index;
    position = index + length;
  }
  return -1;
}

/** @param {Element} target Узел. @param {string} href Проверенный адрес. @returns {void} Только безопасные атрибуты ссылки. */
function linkAttributes(target,href) {
  target.setAttribute('href',href);
  if (/^https?:\/\//i.test(href)) {
    target.setAttribute('target','_blank');
    target.setAttribute('rel','noopener noreferrer');
  }
}

/**
 * Узнаёт только абсолютный локальный путь для инертной подписи, не для доступа к файлу.
 * @param {string} value Путь /home/, /Users/, /mnt/ или /tmp/, включая пробелы; до4096 символов.
 * @returns {boolean} true означает только span/title. Сырые и percent-encoded управляющие знаки отклоняются.
 */
function localDestination(value) {
  if (typeof value !== 'string' || value.length > 4096 || !/^\/(?:home|Users|mnt|tmp)\//.test(value)) return false;
  let decoded = value;
  for (let round = 0; round < 3; round++) {
    if (/[\p{Cc}\p{Cf}\u2028\u2029]/u.test(decoded)) return false;
    try { const next = decodeURIComponent(decoded); if (next === decoded) break; decoded = next; }
    catch { break; }
  }
  return !/[\p{Cc}\p{Cf}\u2028\u2029]/u.test(decoded);
}

/**
 * Считывает обычную Markdown-ссылку или изображение без загрузки ресурса.
 * @returns {object|null} Публичные label/href/end; вложенные скобки адреса ограничены четырьмя уровнями.
 */
function readLink(source,start,budget) {
  const image = source[start] === '!';
  const begin = start + (image ? 2 : 1);
  let close = begin;
  let brackets = 1;
  while (close < source.length && close - begin < 4096) {
    if (source[close] === '\\') { close += 2; continue; }
    if (source[close] === '[' && ++brackets > 4) return null;
    if (source[close] === ']' && --brackets === 0) break;
    close++;
  }
  budget.work -= close - begin;
  if (source[close] !== ']' || source[close + 1] !== '(') return null;
  let end = close + 2;
  let depth = 1;
  while (end < source.length && end - close < 4096 && depth > 0) {
    if (source[end] === '\\') { end += 2; continue; }
    if (source[end] === '(' && ++depth > 4) return null;
    if (source[end] === ')') depth--;
    if (depth > 0) end++;
  }
  budget.work -= end - close;
  if (depth !== 0) return null;
  const raw = source.slice(close + 2,end).trim();
  const href = raw.startsWith('<') && raw.endsWith('>') ? raw.slice(1,-1) : raw;
  const unescaped = href.replace(/\\(.)/g,(whole,character) => PUNCTUATION.test(character) ? character : whole);
  return {label:source.slice(begin,close),href:unescaped,end:end + 1,image};
}

/**
 * Добавляет inline-форматирование только DOM-узлами; неизвестный синтаксис остаётся текстом.
 * @param {Node} target Контейнер. @param {string} source Текст без HTML. @param {object} budget Общие nodes/work.
 * @param {number} depth Глубина до8. @returns {void} Не выполняет сеть, файлы или автоматическое копирование.
 */
export function appendInline(target,source,budget,depth = 0) {
  if (depth >= 8 || budget.work <= 0 || budget.nodes <= 0) { target.append(document.createTextNode(source)); return; }
  let buffer = '';
  let index = 0;
  const flush = () => { if (buffer) { target.append(document.createTextNode(buffer)); buffer = ''; } };
  while (index < source.length) {
    if (--budget.work <= 0 || budget.nodes <= 0) { buffer += source.slice(index); break; }
    const character = source[index];
    if (character === '\\' && PUNCTUATION.test(source[index + 1] || '')) { buffer += source[index + 1]; index += 2; continue; }
    const token = inlineToken(source,index,budget,depth);
    if (token) { flush(); target.append(token.node); index = token.end; }
    else if ('*_`~'.includes(character)) {
      const length = runLength(source,index);
      buffer += source.slice(index,index + length); index += length;
    } else { buffer += character; index++; }
  }
  flush();
}

/** @returns {object|null} Одна ограниченная inline-конструкция; при незакрытии оставляет исходный текст. */
function inlineToken(source,index,budget,depth) {
  const character = source[index];
  if (character === '`') return codeToken(source,index,budget);
  if (character === '[' || character === '!' && source[index + 1] === '[') return linkToken(source,index,budget,depth);
  if (character === '*' || character === '_' || source.startsWith('~~',index)) return emphasisToken(source,index,budget,depth);
  if (character === '<' && /^https?:\/\//i.test(source.slice(index + 1,index + 9))) {
    const end = source.indexOf('>',index + 1);
    if (end > index && end - index <= 4096) return bareLink(source.slice(index + 1,end),end + 1,budget);
  }
  if ((index === 0 || /[\s(]/.test(source[index - 1])) && /^https?:\/\//i.test(source.slice(index,index + 8))) {
    const match = /^https?:\/\/[^\s<>]+/i.exec(source.slice(index,index + 4096));
    if (match) { const url = match[0].replace(/[.,;:!?]+$/,''); return bareLink(url,index + url.length,budget); }
  }
  return null;
}

/** @returns {object|null} Inline-code с точной длиной backtick-разделителя, без изменения содержимого. */
function codeToken(source,index,budget) {
  const marker = '`'.repeat(runLength(source,index));
  const end = closing(source,marker,index + marker.length,budget);
  if (end < 0) return null;
  const code = element('code',budget);
  if (!code) return null;
  code.textContent = source.slice(index + marker.length,end);
  return {node:code,end:end + marker.length};
}

/** @returns {object|null} Ссылка или ссылка-подпись изображения; img никогда не создаётся. */
function linkToken(source,index,budget,depth) {
  const token = readLink(source,index,budget);
  if (!token) return null;
  const local = localDestination(token.href);
  if (/^\/(?:home|Users|mnt|tmp)\//.test(token.href) && !local) return null;
  if (!local && !safeHref(token.href)) return null;
  const anchor = element(local ? 'span' : 'a',budget);
  if (!anchor) return null;
  if (local) { anchor.className = 'md-local-file'; anchor.setAttribute('title',token.href); }
  else linkAttributes(anchor,token.href);
  if (token.image) anchor.textContent = 'Изображение: ' + (token.label || token.href);
  else appendInline(anchor,token.label,budget,depth + 1);
  return {node:anchor,end:token.end};
}

/** @returns {object|null} Строго разрешённый autolink без сетевых запросов. */
function bareLink(value,end,budget) {
  const href = safeHref(value);
  if (!href) return null;
  const anchor = element('a',budget);
  if (!anchor) return null;
  linkAttributes(anchor,href);
  anchor.textContent = value;
  return {node:anchor,end};
}

/** @returns {object|null} Bold/emphasis/strike; рекурсивность ограничена общим depth/work. */
function emphasisToken(source,index,budget,depth) {
  const character = source[index];
  const count = Math.min(runLength(source,index),3);
  if (character === '~' && count !== 2 || /\s/.test(source[index + count] || '')) return null;
  if (character === '_' && /[\p{L}\p{N}]/u.test(source[index - 1] || '')) return null;
  const marker = character.repeat(count);
  const end = closing(source,marker,index + count,budget);
  if (end <= index + count) return null;
  const outer = element(character === '~' ? 'del' : count >= 2 ? 'strong' : 'em',budget);
  if (!outer) return null;
  const inner = count === 3 ? element('em',budget) : outer;
  if (!inner) return null;
  if (inner !== outer) outer.append(inner);
  appendInline(inner,source.slice(index + count,end),budget,depth + 1);
  return {node:outer,end:end + count};
}
