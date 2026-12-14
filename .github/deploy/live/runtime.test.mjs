import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { copyFile, mkdir, mkdtemp, readFile, rm, symlink, writeFile } from 'node:fs/promises';
import { createServer, request } from 'node:http';
import { spawnSync } from 'node:child_process';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import ts from 'typescript';
import config from './astro.config.mjs';
import { createLiveHandler, LIVE_ORIGIN, validateRuntimeEnvironment } from './server.mjs';

const identity = { release: 'live-20261205220000', commit: 'a'.repeat(40), indexingEnabled: false };
const environment = { API_BACKEND_URL: LIVE_ORIGIN, MIDIA_RELEASE: identity.release, MIDIA_COMMIT: identity.commit };
const source = await readFile(new URL('./api-base.ts', import.meta.url), 'utf8');
const compiled = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.ESNext, target: ts.ScriptTarget.ES2022 } }).outputText;
const { resolveLiveApiOrigin } = await import(`data:text/javascript;base64,${Buffer.from(compiled).toString('base64')}`);
let frontend;
let port;
const handled = [];

before(async () => {
  frontend = createServer(createLiveHandler((req, res) => {
    handled.push(req.url);
    if (req.url === '/broken') throw new Error('private diagnostic');
    res.writeHead(200, { 'Content-Type': 'text/html' });
    res.end('<main>Astro fixture</main>');
  }, identity));
  await new Promise(resolve => frontend.listen(0, '127.0.0.1', resolve));
  port = frontend.address().port;
});

after(async () => {
  if (frontend) await new Promise(resolve => frontend.close(resolve));
});

function send(path, options = {}) {
  return new Promise((resolve, reject) => {
    const req = request({ hostname: '127.0.0.1', port, path, ...options }, res => {
      const chunks = [];
      res.on('data', chunk => chunks.push(chunk));
      res.on('end', () => resolve({ status: res.statusCode, headers: res.headers, body: Buffer.concat(chunks) }));
      res.on('error', reject);
    });
    req.on('error', reject);
    req.end();
  });
}

test('health reports the deployed commit and release without caching or indexing', async () => {
  const response = await send('/_live/health?verify=1');
  assert.equal(response.status, 200);
  assert.deepEqual(JSON.parse(response.body), { status: 'ok', service: 'frontend', ...identity });
  assert.equal(response.headers['x-midia-release'], identity.release);
  assert.equal(response.headers['x-midia-commit'], identity.commit);
  assert.equal(response.headers['x-robots-tag'], 'noindex, nofollow');
  assert.equal(response.headers['cache-control'], 'no-store');
  assert.equal(Number(response.headers['content-length']), response.body.length);
  assert.equal((await send('/_live/health', { method: 'HEAD' })).body.length, 0);
  assert.equal((await send('/_live/health', { method: 'POST' })).status, 405);
});

test('misrouted PHP, API and media requests fail closed without invoking Astro', async () => {
  for (const path of ['/api', '/api/health?x=1', '/sanctum/csrf-cookie', '/storage/photo.png', '/%61pi/health', '/api%2fhealth']) {
    const count = handled.length;
    const response = await send(path);
    assert.equal(response.status, 502, path);
    assert.equal(JSON.parse(response.body).code, 'LIVE_BACKEND_ROUTING_ERROR');
    assert.equal(response.headers['x-robots-tag'], 'noindex, nofollow');
    assert.equal(handled.length, count);
  }
});

test('ordinary routes reach Astro while errors return no private diagnostics', async () => {
  for (const path of ['/shop', '/api-example', '/sanctum-info', '/storage-guide']) {
    const response = await send(path);
    assert.equal(response.status, 200);
    assert.match(response.body.toString(), /Astro fixture/);
    assert.equal(response.headers['x-robots-tag'], 'noindex, nofollow');
  }
  const failure = await send('/broken');
  assert.equal(failure.status, 500);
  assert.doesNotMatch(failure.body.toString(), /private diagnostic/);
  assert.equal((await send('/%zz')).status, 400);
});

test('search launch leaves public routes to Astro and excludes admin, errors and health', async () => {
  const server = createServer(createLiveHandler((req, res) => {
    if (req.url === '/broken') throw new Error('fixture');
    res.end('OK');
  }, { ...identity, indexingEnabled: true }));
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const requestPath = path => send(path, { port: server.address().port });
  try {
    for (const path of ['/', '/shop', '/services/ventilation', '/robots.txt', '/sitemap-index.xml']) {
      assert.equal((await requestPath(path)).headers['x-robots-tag'], undefined, path);
    }
    for (const path of ['/admin', '/admin/login', '/_live/health', '/broken', '/api', '/%zz']) {
      assert.equal((await requestPath(path)).headers['x-robots-tag'], 'noindex, nofollow', path);
    }
  } finally {
    await new Promise(resolve => server.close(resolve));
  }
});

test('runtime requires the Live origin and traceable identity; fixture mode is forbidden', () => {
  assert.deepEqual(validateRuntimeEnvironment(environment), identity);
  assert.equal(validateRuntimeEnvironment({ ...environment, MIDIA_SEARCH_INDEXING: 'true' }).indexingEnabled, false);
  assert.equal(validateRuntimeEnvironment({ ...environment, MIDIA_SEARCH_INDEXING: 'enabled' }).indexingEnabled, true);
  for (const API_BACKEND_URL of [undefined, 'http://midiametal.com', 'https://example.com', 'http://127.0.0.1:8000', `${LIVE_ORIGIN}/api`, `${LIVE_ORIGIN}?x=1`]) {
    assert.throws(() => validateRuntimeEnvironment({ ...environment, API_BACKEND_URL }), /API_BACKEND_URL/);
  }
  assert.throws(() => validateRuntimeEnvironment({ ...environment, BUILD_TEST_MODE: 'true' }), /forbidden/);
  assert.throws(() => validateRuntimeEnvironment({ ...environment, MIDIA_COMMIT: 'abc' }), /MIDIA_COMMIT/);
  assert.throws(() => validateRuntimeEnvironment({ ...environment, MIDIA_RELEASE: 'release\r\nheader' }), /MIDIA_RELEASE/);
  for (const MIDIA_RELEASE of ['qa-20261205220000', 'live-123', '../live-20261205220000']) {
    assert.throws(() => validateRuntimeEnvironment({ ...environment, MIDIA_RELEASE }), /MIDIA_RELEASE/);
  }
});

test('both direct and Passenger startup validate configuration before loading an artifact', () => {
  const entry = new URL('./server.mjs', import.meta.url);
  const env = { ...process.env, ...environment, BUILD_TEST_MODE: 'true', MIDIA_RUNTIME_AUTOSTART: 'enabled' };
  for (const args of [[entry.pathname], ['--input-type=module', '-e', `await import(${JSON.stringify(entry.href)})`]]) {
    const result = spawnSync(process.execPath, args, { env, encoding: 'utf8', timeout: 5000 });
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /BUILD_TEST_MODE is forbidden/);
    assert.doesNotMatch(result.stderr, /ERR_MODULE_NOT_FOUND/);
  }
});

test('SSR API origin has no default; only explicit build fixtures can use loopback HTTP', () => {
  assert.equal(resolveLiveApiOrigin(environment), LIVE_ORIGIN);
  assert.throws(() => resolveLiveApiOrigin({}), /requires API_BACKEND_URL/);
  for (const origin of ['https://example.com', `${LIVE_ORIGIN}/api`, `${LIVE_ORIGIN}?x=1`, 'http://127.0.0.1:8000']) {
    assert.throws(() => resolveLiveApiOrigin({ API_BACKEND_URL: origin }), /must be/);
  }
  for (const origin of ['http://127.0.0.1:8013', 'http://localhost:8013', 'http://[::1]:8013']) {
    assert.equal(resolveLiveApiOrigin({ API_BACKEND_URL: origin, BUILD_TEST_MODE: 'true' }), origin);
  }
  for (const origin of [LIVE_ORIGIN, 'http://example.com', 'https://localhost:8013', 'http://user:pass@localhost:8013', 'http://localhost:8013/api']) {
    assert.throws(() => resolveLiveApiOrigin({ API_BACKEND_URL: origin, BUILD_TEST_MODE: 'true' }), /loopback HTTP/);
  }
});

test('Live config fixes browser requests and content rendering to the intended environment', () => {
  assert.equal(config.site, LIVE_ORIGIN);
  assert.equal(config.vite.define['import.meta.env.MIDIA_LIVE_BUILD'], 'true');
  assert.deepEqual(config.image.domains, ['midiametal.com']);
  assert.equal(config.vite.define['import.meta.env.PUBLIC_API_URL'], JSON.stringify('/api'));
  assert.deepEqual(config.vite.server.proxy, {});
  const integration = config.integrations.find(item => item.name === 'live-public-pages-render-at-request-time');
  for (const component of ['src/pages/faq.astro', 'src/pages/login.astro', 'src/pages/blog/[slug].astro']) {
    const route = { component, prerender: true };
    integration.hooks['astro:route:setup']({ route });
    assert.equal(route.prerender, false);
  }
  const admin = { component: 'src/pages/admin/[...path].astro', prerender: true };
  integration.hooks['astro:route:setup']({ route: admin });
  assert.equal(admin.prerender, true);
});

async function phpFixture(run) {
  const directory = await mkdtemp(join(tmpdir(), 'midia-live-entry-'));
  try {
    const entryDirectory = join(directory, 'public_html', '__live_laravel__');
    const root = join(directory, '.midia-live');
    const release = join(root, 'releases', identity.release);
    await mkdir(entryDirectory, { recursive: true });
    await mkdir(join(release, 'backend', 'public'), { recursive: true });
    await copyFile(new URL('./php-entry.php', import.meta.url), join(entryDirectory, 'index.php'));
    const manifest = { repository: 'Mahmut-Mese/midia-metal', domain: 'midiametal.com', release: identity.release, source_commit: identity.commit };
    await writeFile(join(release, 'release.json'), JSON.stringify(manifest));
    await writeFile(join(release, 'backend', 'public', 'index.php'), '<?php $GLOBALS["reached_backend"] = true;');
    await symlink(`releases/${identity.release}`, join(root, 'current'));
    const requestPhp = (host = 'midiametal.com', path = '/api/v1/products') => {
      const script = `
        $_SERVER['HTTP_HOST'] = $argv[1]; $_SERVER['REQUEST_URI'] = $argv[2];
        register_shutdown_function(function () {
          echo "\\nRESULT:".json_encode(['status' => http_response_code() ?: 200,
            'backend' => $GLOBALS['reached_backend'] ?? false,
            'script_name' => $_SERVER['SCRIPT_NAME'] ?? null,
            'php_self' => $_SERVER['PHP_SELF'] ?? null]);
        });
        require $argv[3];
      `;
      const result = spawnSync('php', ['-r', script, host, path, join(entryDirectory, 'index.php')], { encoding: 'utf8', timeout: 5000 });
      assert.equal(result.status, 0, result.stderr);
      const marker = result.stdout.lastIndexOf('RESULT:');
      assert.notEqual(marker, -1, result.stdout);
      return JSON.parse(result.stdout.slice(marker + 7));
    };
    await run({ directory, root, release, manifest, requestPhp });
  } finally {
    await rm(directory, { recursive: true, force: true });
  }
}

test('PHP dispatch validates the main hostname and path before opening the backend', async () => {
  await phpFixture(async ({ requestPhp }) => {
    for (const [host, path] of [
      ['test.midiametal.com', '/api/v1/products'], ['www.midiametal.com', '/api/v1/products'],
      ['midiametal.com', '/shop'], ['midiametal.com', '/__live_laravel__/index.php'],
      ['midiametal.com', '/api-example'],
    ]) {
      assert.deepEqual(requestPhp(host, path), { status: 404, backend: false, script_name: 'Standard input code', php_self: 'Standard input code' });
    }
    for (const path of ['/api/v1/products', '/sanctum/csrf-cookie']) {
      assert.deepEqual(requestPhp('midiametal.com', path), { status: 200, backend: true, script_name: '/index.php', php_self: '/index.php' });
    }
  });
});

test('PHP dispatch rejects mismatched or missing release identity', async () => {
  await phpFixture(async ({ release, manifest, requestPhp }) => {
    for (const mutation of [
      { domain: 'test.midiametal.com' }, { repository: 'someone/else' },
      { release: 'live-20000101000000' }, { source_commit: 'invalid' },
    ]) {
      await writeFile(join(release, 'release.json'), JSON.stringify({ ...manifest, ...mutation }));
      const response = requestPhp();
      assert.equal(response.status, 503);
      assert.equal(response.backend, false);
    }
    await rm(join(release, 'release.json'));
    assert.equal(requestPhp().status, 503);
  });
});

test('PHP dispatch rejects current links outside the managed live release directory', async () => {
  await phpFixture(async ({ directory, root, requestPhp }) => {
    await rm(join(root, 'current'));
    await symlink(directory, join(root, 'current'));
    const response = requestPhp();
    assert.equal(response.status, 503);
    assert.equal(response.backend, false);
  });
});
