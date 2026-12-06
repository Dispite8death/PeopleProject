import { createHash } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { readFile, writeFile, readdir, mkdir, mkdtemp, rename, rm, access } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const sourceRoot = path.join(root, 'public/assets/js');
const buildRoot = path.join(sourceRoot, 'build');

/**
 * Находит только собственные JavaScript-модули; производные файлы не включаются.
 * @param {string} directory Абсолютный каталог исходников.
 * @returns {Promise<string[]>} Отсортированные относительные пути модулей.
 */
async function sourceModules(directory = sourceRoot) {
  const files = [];
  for (const item of await readdir(directory, { withFileTypes: true })) {
    if (item.name === 'build' || item.name === 'app.bundle.js' || item.name === 'startup.js') continue;
    const absolute = path.join(directory, item.name);
    if (item.isSymbolicLink()) throw new Error('Символические ссылки в модулях не допускаются.');
    if (item.isDirectory()) files.push(...await sourceModules(absolute));
    else if (item.isFile() && item.name.endsWith('.js')) files.push(path.relative(sourceRoot, absolute));
  }
  return files.sort();
}

/**
 * Проверяет синтаксис платформой Node и вычисляет общую версию дерева модулей.
 * @param {string[]} files Относительные пути из sourceModules.
 * @returns {Promise<{revision:string, contents:Map<string,Buffer>}>} Хеш и исходные байты.
 */
async function verifyModules(files) {
  const hash = createHash('sha256');
  const contents = new Map();
  for (const file of files) {
    const absolute = path.join(sourceRoot, file);
    execFileSync(process.execPath, ['--check', absolute], { stdio: 'pipe' });
    const bytes = await readFile(absolute);
    contents.set(file, bytes);
    hash.update(file.split(path.sep).join('/') + '\0'); hash.update(bytes); hash.update('\0');
  }
  return { revision: hash.digest('hex').slice(0, 16), contents };
}

/**
 * Копирует ESM без трансляции: относительные импорты сохраняются и версионируются вместе.
 * @param {string} revision Версия из 16 hex-символов.
 * @param {Map<string,Buffer>} contents Проверенные исходные модули.
 * @returns {Promise<void>} Завершение атомарной публикации локального дерева.
 */
async function publishModules(revision, contents) {
  await mkdir(buildRoot, { recursive: true });
  const target = path.join(buildRoot, revision);
  try { await access(target); return; } catch {}
  const temporary = await mkdtemp(path.join(buildRoot, '.pending-'));
  try {
    for (const [relative, bytes] of contents) {
      const output = path.join(temporary, relative);
      await mkdir(path.dirname(output), { recursive: true });
      await writeFile(output, bytes, { mode: 0o644 });
    }
    await rename(temporary, target);
  } finally { await rm(temporary, { recursive: true, force: true }); }
}

/**
 * Публикует манифест только после готовности всех модулей.
 * @param {string} revision Версия полного дерева.
 * @param {number} count Число собственных модулей.
 * @returns {Promise<void>} Завершение атомарной записи безопасных метаданных.
 */
async function writeManifest(revision, count) {
  const file = path.join(sourceRoot, 'build-manifest.json');
  const temporary = file + '.tmp';
  const manifest = { schemaVersion: 1, revision, entry: `/assets/js/build/${revision}/app.js`, sourceFiles: count };
  await writeFile(temporary, JSON.stringify(manifest, null, 2) + '\n', { mode: 0o644 });
  await rename(temporary, file);
}

const modules = await sourceModules();
const { revision, contents } = await verifyModules(modules);
await publishModules(revision, contents);
await writeManifest(revision, modules.length);
console.log(`Проверено ${modules.length} ESM-модулей; версия ${revision}. Внешних frontend-зависимостей нет.`);
