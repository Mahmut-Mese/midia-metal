import { createServer } from 'node:http';
import { loadEnvFile } from 'node:process';
import { pathToFileURL } from 'node:url';
import compression from 'compression';

export const LIVE_ORIGIN = 'https://midiametal.com';

export function validateRuntimeEnvironment(env) {
  if (env.BUILD_TEST_MODE && env.BUILD_TEST_MODE !== 'false') {
    throw new Error('BUILD_TEST_MODE is forbidden in the deployed Live runtime.');
  }
  if (![LIVE_ORIGIN, `${LIVE_ORIGIN}/`].includes(env.API_BACKEND_URL)) {
    throw new Error('Live API_BACKEND_URL must be https://midiametal.com.');
  }
  if (!/^live-[0-9]{14}$/.test(env.MIDIA_RELEASE || '')) {
    throw new Error('Live requires a valid MIDIA_RELEASE.');
  }
  if (!/^[a-f0-9]{40}$/.test(env.MIDIA_COMMIT || '')) {
    throw new Error('Live requires a full MIDIA_COMMIT SHA.');
  }
  return { release: env.MIDIA_RELEASE, commit: env.MIDIA_COMMIT, indexingEnabled: env.MIDIA_SEARCH_INDEXING === 'enabled' };
}

function json(req, res, status, payload) {
  if (res.destroyed || res.writableEnded) return;
  if (res.headersSent) { res.destroy(); return; }
  const body = Buffer.from(JSON.stringify(payload));
  res.writeHead(status, {
    'X-Robots-Tag': 'noindex, nofollow',
    'Content-Type': 'application/json; charset=utf-8',
    'Cache-Control': 'no-store',
    'Content-Length': body.length,
  });
  res.end(req.method === 'HEAD' ? undefined : body);
}

/** Inject the Astro handler so routing and release identity are testable without a build. */
export function createLiveHandler(astroHandler, identity) {
  if (typeof astroHandler !== 'function') throw new TypeError('An Astro request handler is required.');
  const compress = compression({ threshold: 1024, level: 6 });
  return (req, res) => {
    res.setHeader('X-Midia-Release', identity.release);
    res.setHeader('X-Midia-Commit', identity.commit);
    let pathname;
    try {
      pathname = decodeURIComponent(new URL(req.url, LIVE_ORIGIN).pathname).replace(/\/{2,}/g, '/');
    } catch {
      json(req, res, 400, { message: 'Invalid request path.' });
      return;
    }
    // Admin HTML is prerendered and bypasses the Astro page middleware.
    if (!identity.indexingEnabled || /^\/admin(?:\/|$)/i.test(pathname)) {
      res.setHeader('X-Robots-Tag', 'noindex, nofollow');
    }
    if (/^\/(?:api|sanctum|storage)(?:\/|$)/i.test(pathname)) {
      // PHP must receive these paths before Node. Never proxy to our own hostname:
      // a routing mistake should fail immediately instead of recursing over HTTP.
      json(req, res, 502, { message: 'Live backend routing is unavailable.', code: 'LIVE_BACKEND_ROUTING_ERROR' });
      return;
    }
    if (pathname === '/_live/health') {
      if (!['GET', 'HEAD'].includes(req.method)) {
        res.setHeader('Allow', 'GET, HEAD');
        json(req, res, 405, { message: 'Method not allowed.' });
        return;
      }
      json(req, res, 200, { status: 'ok', service: 'frontend', ...identity });
      return;
    }
    compress(req, res, () => {
      try {
        Promise.resolve(astroHandler(req, res)).catch(() => json(req, res, 500, { message: 'The frontend is temporarily unavailable.' }));
      } catch {
        json(req, res, 500, { message: 'The frontend is temporarily unavailable.' });
      }
    });
  };
}

function loadReleaseEnvironment() {
  try {
    loadEnvFile(new URL('./.env', import.meta.url));
  } catch (error) {
    if (error.code !== 'ENOENT') throw error;
  }
}

export async function startLiveServer() {
  const identity = validateRuntimeEnvironment(process.env);
  process.env.ASTRO_NODE_AUTOSTART = 'disabled';
  const { handler } = await import('./dist/server/entry.mjs');
  const server = createServer(createLiveHandler(handler, identity));
  server.listen(process.env.PORT || 4321, process.env.HOST || '0.0.0.0', () => {
    console.log(`Midia Live frontend running: ${identity.release} (${identity.commit}).`);
  });
  for (const signal of ['SIGTERM', 'SIGINT']) {
    process.once(signal, () => {
      server.close(() => process.exit(0));
      setTimeout(() => process.exit(1), 10000).unref();
    });
  }
  return server;
}

// Passenger may import its configured startup file instead of invoking it as the
// main script. Its release .env opts in explicitly; test imports stay inert.
loadReleaseEnvironment();
if (process.env.MIDIA_RUNTIME_AUTOSTART === 'enabled'
    || (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href)) {
  await startLiveServer();
}
