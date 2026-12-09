/** Независимый inert-DOM/VM тест Markdown; запуск: node --experimental-vm-modules tests/test_markdown.mjs. */
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import path from 'node:path';
import vm from 'node:vm';
import {fileURLToPath} from 'node:url';
import {performance} from 'node:perf_hooks';
import {createHash} from 'node:crypto';
import {FakeNode,documentFixture,walk} from './markdown-fake-dom.mjs';

const root = path.resolve(process.argv[2] ?? path.join(path.dirname(fileURLToPath(import.meta.url)), '../web'));
const clipboard = [];
const context = vm.createContext({document:documentFixture(), URL, Node:FakeNode,
  navigator:{clipboard:{writeText:async text => { clipboard.push(text); }}},
  location:new URL('https://preview.invalid/'), console:{log(){},warn(){},error(){}},
  setTimeout:() => 1, clearTimeout:() => {}, performance});
const modules = new Map();
async function load(filename) {
  filename = path.resolve(filename);
  if (!filename.startsWith(root + path.sep) || !filename.endsWith('.js')) throw new Error('Unexpected renderer import');
  if (modules.has(filename)) return modules.get(filename);
  const module = new vm.SourceTextModule(await fs.readFile(filename,'utf8'), {context,identifier:filename});
  modules.set(filename,module);
  await module.link((specifier, parent) => {
    if (!specifier.startsWith('./')) throw new Error('Only renderer-local imports allowed');
    return load(path.resolve(path.dirname(parent.identifier),specifier));
  });
  return module;
}
const main = await load(path.join(root,'markdown.js'));
await main.evaluate({timeout:2000});
const inline = modules.get(path.join(root,'markdown-inline.js'));
assert.equal(typeof main.namespace.renderMarkdown,'function');
assert.equal(typeof inline.namespace.safeHref,'function');
context.render = main.namespace.renderMarkdown;

function render(text, timeout = 2000) {
  context.input = text;
  vm.runInContext('output = render(input)',context,{timeout});
  const result = context.output;
  assert.equal(result?.nodeType,11,'renderMarkdown returns DocumentFragment');
  return result;
}
const tags = (tree, name) => walk(tree).filter(node => node.localName === name);
function safeTree(tree) {
  for (const node of walk(tree)) {
    assert(!['script','iframe','object','embed','img','form','input','link','style'].includes(node.localName), 'No active/remote-resource element');
    for (const [key] of node.attributes) assert(!/^on/i.test(key),'No inline event attribute');
    if (node.hasAttribute('href')) {
      const href = node.getAttribute('href');
      assert(['http:','https:'].includes(new URL(href,'https://preview.invalid/').protocol),'Only safe navigation protocol');
      assert(!href.startsWith('//'),'No protocol-relative href');
    }
  }
}
function depth(tree) {
  let maximum = 0;
  const stack = [[tree,0]];
  while (stack.length) {
    const [node,value] = stack.pop(); maximum = Math.max(maximum,value);
    for (const child of node.childNodes) stack.push([child,value + 1]);
  }
  return maximum;
}
const results = [];
async function test(name, run) {
  const start = performance.now();
  try { await run(); results.push({name,passed:true,milliseconds:Math.round(performance.now()-start)}); }
  catch (error) { results.push({name,passed:false,error:String(error.message).slice(0,300)}); }
}

await test('headings_emphasis_strike_inline_code', () => {
  const tree = render('## Тема\n\n**Важно** и *курсив* и ~~старое~~ и `<x>&`');
  assert.equal(tags(tree,'h2')[0].textContent,'Тема');
  assert.equal(tags(tree,'strong')[0].textContent,'Важно');
  assert.equal(tags(tree,'em')[0].textContent,'курсив');
  assert.equal(tags(tree,'del')[0].textContent,'старое');
  assert.equal(tags(tree,'code')[0].textContent,'<x>&'); safeTree(tree);
});
await test('nested_lists_and_non_one_ordered_start', () => {
  const tree = render('3. Первый\n4. Второй\n   - Подпункт\n   - Ещё');
  assert.equal(tags(tree,'ol')[0].getAttribute('start'),'3');
  assert.equal(tags(tree,'ol').length,1); assert.equal(tags(tree,'ul').length,1);
  assert(tags(tree,'li').some(node => tags(node,'ul').length === 1)); safeTree(tree);
});
await test('nested_quotes_and_formatted_content', () => {
  const tree = render('> Цитата\n>\n> > **Вложено**');
  assert.equal(tags(tree,'blockquote').length,2);
  assert.equal(tags(tree,'strong')[0].textContent,'Вложено'); safeTree(tree);
});
await test('tables_escaped_pipe_and_inline_code_pipe', () => {
  const tree = render('| Имя | Значение |\n| --- | :---: |\n| a\\|b | `c|d` |');
  assert.equal(tags(tree,'table').length,1); assert.equal(tags(tree,'th').length,2);
  assert.deepEqual(tags(tree,'td').map(node => node.textContent),['a|b','c|d']); safeTree(tree);
});
for (const ending of ['\n','\r\n']) {
  await test(`fence_exact_${ending.length === 1 ? 'lf' : 'crlf'}`, () => {
    const code = `  const x = "<x>&";${ending}\tkeep  ;${ending}`;
    const tree = render('```js' + ending + code + '```' + ending);
    assert.equal(tags(tree,'code')[0].textContent,code);
    assert.equal(tags(tree,'a').length,0); safeTree(tree);
  });
}
await test('unclosed_fence_no_invented_final_newline', () => {
  const code = '  raw <x>&\nlast';
  const tree = render('```text\n' + code);
  assert.equal(tags(tree,'code')[0].textContent,code); safeTree(tree);
});
await test('code_and_language_are_not_html_and_copy_requires_click', async () => {
  clipboard.length = 0;
  const code = '**literal** <img src=x onerror=1> & [x](javascript:alert(1))\n';
  const tree = render('```"><img/src=x/onerror=1>\n' + code + '```');
  assert.equal(tags(tree,'code')[0].textContent,code); assert.equal(clipboard.length,0);
  assert.equal(tags(tree,'strong').length,0); assert.equal(tags(tree,'a').length,0); safeTree(tree);
  await tags(tree,'button')[0].listeners.get('click')[0]({type:'click'});
  assert.deepEqual(clipboard,[code]);
});
await test('raw_html_stays_literal_text', () => {
  const source = '<script>alert(1)</script> <img src=x onerror=alert(1)> <svg/onload=alert(1)>';
  const tree = render(source); assert.equal(tree.textContent,source);
  assert.equal(tags(tree,'svg').length,0); safeTree(tree);
});
await test('unclosed_markdown_is_retained_without_exception', () => {
  const source = 'text **не закрыто [x](https://example.invalid and `code';
  const tree = render(source); assert.equal(tree.textContent,source); safeTree(tree);
});
await test('safe_links_and_images_do_not_load_images', () => {
  const tree = render('[ссылка](https://example.invalid/a) [путь](/docs/a) [раздел](#a) ![рисунок](https://example.invalid/p.png)');
  assert.equal(tags(tree,'a').length,4); assert.equal(tags(tree,'img').length,0);
  for (const node of tags(tree,'a').filter(node => /^https:/i.test(node.href))) {
    assert(node.rel.includes('noopener')); assert(node.rel.includes('noreferrer'));
  }
  safeTree(tree);
});
await test('valid_percent_encoded_spaces_and_escaped_parentheses', () => {
  for (const href of ['https://example.invalid/a%20b','/docs/a%20b','#heading']) {
    assert.equal(inline.namespace.safeHref(href),href);
  }
  const tree = render(String.raw`[x](https://example.invalid/a\(b\))`);
  assert.equal(tags(tree,'a')[0].href,'https://example.invalid/a(b)'); safeTree(tree);
});
await test('table_final_pipe_backslash_parity', () => {
  const tree = render('| A | B |\n| --- | --- |\n' + String.raw`| value | ends\\|`);
  assert.equal(tags(tree,'td')[1].textContent,'ends' + String.fromCharCode(92)); safeTree(tree);
});
await test('wrong_fence_kind_does_not_close_code', () => {
  const tree = render('~~~txt\none\n```\nlast\n~~~');
  assert.equal(tags(tree,'code')[0].textContent,'one\n```\nlast\n'); safeTree(tree);
});
for (const [index, destination] of [
  '/home/user/My Project/main.py:12', '/Users/user/My Documents/report.pdf',
  '/mnt/SSD/Мой проект/app.php:3', '/tmp/result file.txt',
].entries()) {
  await test(`local_caption_root_${index+1}`, () => {
    const tree = render(`[**Подпись файла**](<${destination}>)`);
    const captions = tree.querySelectorAll('.md-local-file');
    assert.equal(captions.length,1); assert.equal(captions[0].localName,'span');
    assert.equal(captions[0].getAttribute('title'),destination);
    assert.equal(captions[0].textContent,'Подпись файла');
    assert.equal(tags(captions[0],'strong')[0].textContent,'Подпись файла');
    assert.equal(captions[0].hasAttribute('href'),false); assert.equal(tags(tree,'a').length,0);
    safeTree(tree);
  });
}
await test('local_caption_without_angle_wrapper_and_literal_html_label', () => {
  const tree = render('[<img src=x onerror=1>](/home/user/main.py:12)');
  assert.equal(tree.querySelectorAll('.md-local-file')[0].textContent,'<img src=x onerror=1>');
  assert.equal(tags(tree,'a').length,0); safeTree(tree);
});
await test('local_caption_rejects_raw_and_encoded_controls_without_anchor', () => {
  for (const value of ['\n','\r','\t','\u0000','\u007f','\u0085','\u200b','\u2028','\u2029',
    '%0a','%0d','%09','%00','%7f','%C2%85','%E2%80%8B','%E2%80%A8','%250a','%25250a']) {
    const tree = render(`[unsafe](</tmp/a${value}b>)`);
    assert.equal(tree.querySelectorAll('.md-local-file').length,0);
    assert.equal(tags(tree,'a').length,0); safeTree(tree);
  }
});
await test('local_caption_does_not_capture_regular_relative_links_or_schemes', () => {
  const tree = render('[docs](/docs/a%20b) [hash](#section) [other](/tmpx/file.txt)');
  assert.equal(tags(tree,'a').length,3); assert.equal(tree.querySelectorAll('.md-local-file').length,0);
  safeTree(tree);
  for (const href of ['file:///home/user/a','javascript:alert(1)','codex://threads/new']) {
    const rejected = render(`[unsafe](${href})`);
    assert.equal(rejected.querySelectorAll('.md-local-file').length,0);
    assert.equal(tags(rejected,'a').length,0); safeTree(rejected);
  }
});
await test('local_caption_syntax_inside_code_remains_code', () => {
  const source = '[label](</tmp/path with spaces.txt>)';
  const tree = render('`' + source + '`');
  assert.equal(tags(tree,'code')[0].textContent,source);
  assert.equal(tree.querySelectorAll('.md-local-file').length,0); safeTree(tree);
});

const unsafe = [
  'javascript:alert(1)', 'JaVaScRiPt:alert(1)', 'data:text/html,<svg/onload=1>',
  'file:///etc/passwd', 'codex://threads/new', 'vscode://file/private',
  '//evil.invalid/x', '\\evil.invalid/x', 'https:\\evil.invalid/x',
  'java\tscript:alert(1)', 'java\nscript:alert(1)', 'java\rscript:alert(1)',
  '\u0000javascript:alert(1)', '\u007fjavascript:alert(1)',
  '%6a%61vascript%3aalert(1)', 'java%73cript%3Aalert(1)',
  'java%2573cript%253Aalert(1)', 'java%252573cript%25253Aalert(1)',
  '%2f%2fevil.invalid', 'https://safe.invalid/%5cfoo',
  'javascript&#58;alert(1)', 'javascript&colon;alert(1)', '&#106;avascript:alert(1)',
  'javascript&#x3a;alert(1)', '%6A%61%76%61%73%63%72%69%70%74%3Aalert(1)',
  'java%09script:alert(1)', '%00javascript:alert(1)', 'vBsCrIpT:msgbox(1)',
  'blob:https://evil.invalid/id', 'mailto:qa@example.invalid', 'https://safe.invalid/%0afoo',
  '%5cevil.invalid', 'https://user:password@safe.invalid/', '\u2028javascript:alert(1)',
  '\u200bjavascript:alert(1)',
];
for (let index = 0; index < unsafe.length; index++) {
  await test(`dangerous_href_${index+1}`, () => {
    assert.equal(inline.namespace.safeHref(unsafe[index]),null,'Unsafe href is plain text');
    const tree = render(`[x](${unsafe[index]})`); assert.equal(tags(tree,'a').length,0); safeTree(tree);
  });
}
await test('dangerous_links_blocked_in_nested_contexts', () => {
  const tree = render('> - **[bad](javascript:alert(1))**\n\n| A |\n| --- |\n| [bad](data:text/html,x) |');
  assert.equal(tags(tree,'a').length,0); safeTree(tree);
});
await test('quoted_link_attribute_payload_cannot_create_event_attributes', () => {
  const tree = render('[x](https://safe.invalid/"onmouseover="alert(1)) <b onclick="x">literal</b>');
  safeTree(tree); assert.equal(tags(tree,'b').length,0);
});
await test('input_cap_200k_and_plain_non_string', () => {
  const tree = render('A'.repeat(200000) + 'MUST_NOT_RENDER_TAIL');
  assert(!tree.textContent.includes('MUST_NOT_RENDER_TAIL')); assert(tree.textContent.length <= 200100);
  assert.equal(render(null).textContent,''); assert.equal(render({secret:'not rendered'}).textContent,'');
});
await test('deep_quotes_stop_at_depth_cap', () => {
  const tree = render('> '.repeat(4000) + 'DEPTH_MARKER');
  assert(tags(tree,'blockquote').length <= 8); assert(depth(tree) <= 20);
  assert(tree.textContent.includes('DEPTH_MARKER')); safeTree(tree);
});
await test('deep_lists_are_bounded', () => {
  const text = Array.from({length:500},(_value,index) => ' '.repeat(index*2) + '- item').join('\n');
  const tree = render(text); assert(depth(tree) <= 35); safeTree(tree);
});
for (const [name,input] of [
  ['long_unclosed_inline_ticks','x' + '`'.repeat(199990)],
  ['long_unclosed_inline_stars','x' + '*'.repeat(199990)],
  ['fence_cr_suffix','`'.repeat(199990) + '\rX'],
  ['unclosed_brackets','['.repeat(200000)],
  ['many_table_columns','|' + 'x|'.repeat(20000) + '\n|' + '---|'.repeat(20000)],
  ['many_inline_tokens','*a* '.repeat(50000)],
]) {
  await test(`budget_${name}`, () => {
    const tree = render(input,2500); const nodes = walk(tree);
    assert(nodes.filter(node => node.nodeType === 1).length <= 10005,'Element budget respected');
    assert(nodes.length <= 35000,'Text/fragment nodes bounded'); safeTree(tree);
  });
}
const failed = results.filter(result => !result.passed);
const sourceHashes = {};
for (const name of ['markdown.js','markdown-inline.js','markdown-widgets.js']) {
  sourceHashes[name] = createHash('sha256').update(await fs.readFile(path.join(root,name))).digest('hex');
}
console.log(JSON.stringify({tests:results.length,passed:results.length-failed.length,failed:failed.length,
  failures:failed,sourceHashes,slowest:results.filter(result => result.passed).sort((a,b) => b.milliseconds-a.milliseconds).slice(0,4)}));
process.exitCode = failed.length ? 1 : 0;
