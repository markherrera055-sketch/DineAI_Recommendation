/**
 * Renders the DineAI app icons (public/icons/*.png, public/apple-touch-icon.png) from the SVG
 * masters in pwa/icons/. The PNGs are committed, so this only needs to run after the artwork
 * changes:
 *
 *     node pwa/generate-icons.js            (from the frontend folder)
 *
 * It drives a locally installed Chrome or Edge in headless mode over the DevTools protocol
 * (Node 22+ has WebSocket built in), so it adds no npm dependency. Set CHROME_PATH to use
 * another browser binary.
 */
import { spawn } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import process from 'node:process';

const root = join(import.meta.dirname, '..');
const svg = (name) => readFileSync(join(import.meta.dirname, 'icons', name), 'utf8');

const standard = svg('icon.svg');
// iOS draws its own rounded corners and fills transparent pixels with black, so the Apple
// icon is the same artwork as a full square.
const square = standard.replace(/ rx="[^"]*"/, '');
const maskable = svg('icon-maskable.svg');

const OUTPUTS = [
  { file: 'public/icons/icon-192.png', size: 192, source: standard },
  { file: 'public/icons/icon-512.png', size: 512, source: standard },
  { file: 'public/icons/maskable-192.png', size: 192, source: maskable },
  { file: 'public/icons/maskable-512.png', size: 512, source: maskable },
  { file: 'public/apple-touch-icon.png', size: 180, source: square },
];

const BROWSERS = [
  process.env.CHROME_PATH,
  'C:/Program Files/Google/Chrome/Application/chrome.exe',
  'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
  '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
  '/usr/bin/google-chrome',
  '/usr/bin/chromium',
].filter(Boolean);

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

const binary = BROWSERS.find((path) => existsSync(path));
if (!binary) throw new Error('Chrome or Edge was not found. Set CHROME_PATH to a Chromium-based browser.');

const port = 9400 + Math.floor(Math.random() * 400);
const profile = mkdtempSync(join(tmpdir(), 'dineai-icons-'));
const browser = spawn(binary, ['--headless=new', `--remote-debugging-port=${port}`, `--user-data-dir=${profile}`, '--no-first-run', 'about:blank'], {
  stdio: 'ignore',
});

try {
  let endpoint;
  for (let attempt = 0; attempt < 50 && !endpoint; attempt++) {
    try {
      endpoint = (await (await fetch(`http://127.0.0.1:${port}/json/version`)).json()).webSocketDebuggerUrl;
    } catch {
      await sleep(200);
    }
  }
  if (!endpoint) throw new Error('The headless browser did not start.');

  const socket = new WebSocket(endpoint);
  await new Promise((resolve) => socket.addEventListener('open', resolve, { once: true }));
  let nextId = 1;
  const pending = new Map();
  socket.addEventListener('message', ({ data }) => {
    const message = JSON.parse(data);
    if (!pending.has(message.id)) return;
    const { resolve, reject } = pending.get(message.id);
    pending.delete(message.id);
    if (message.error) reject(new Error(message.error.message));
    else resolve(message.result);
  });
  const send = (method, params = {}, sessionId) =>
    new Promise((resolve, reject) => {
      const id = nextId++;
      pending.set(id, { resolve, reject });
      socket.send(JSON.stringify({ id, method, params, sessionId }));
    });

  const { targetId } = await send('Target.createTarget', { url: 'about:blank' });
  const { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });
  const page = (method, params) => send(method, params, sessionId);
  await page('Page.enable');
  // Transparent page background, so the rounded icon keeps transparent corners.
  await page('Emulation.setDefaultBackgroundColorOverride', { color: { r: 0, g: 0, b: 0, a: 0 } });

  for (const { file, size, source } of OUTPUTS) {
    await page('Emulation.setDeviceMetricsOverride', { width: size, height: size, deviceScaleFactor: 1, mobile: false });
    const image = `data:image/svg+xml;base64,${Buffer.from(source).toString('base64')}`;
    const html = `<!doctype html><style>html,body{margin:0;background:transparent}img{display:block}</style><img src="${image}" width="${size}" height="${size}">`;
    await page('Page.navigate', { url: `data:text/html;base64,${Buffer.from(html).toString('base64')}` });
    await sleep(300);
    const { data } = await page('Page.captureScreenshot', { format: 'png', clip: { x: 0, y: 0, width: size, height: size, scale: 1 } });
    writeFileSync(join(root, file), Buffer.from(data, 'base64'));
    console.log(`${file} (${size}x${size})`);
  }
  socket.close();
} finally {
  browser.kill();
  await sleep(300);
  rmSync(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
}
