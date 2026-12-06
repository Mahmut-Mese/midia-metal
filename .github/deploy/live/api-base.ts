const LIVE_ORIGIN = 'https://midiametal.com';

/** Live never falls back to another environment when its configuration is missing. */
export function resolveLiveApiOrigin(env: Record<string, string | undefined>): string {
  let origin: URL;
  try {
    origin = new URL(env.API_BACKEND_URL || '');
  } catch {
    throw new Error('Live requires API_BACKEND_URL.');
  }
  const plainOrigin = !origin.username && !origin.password && origin.pathname === '/'
    && !origin.search && !origin.hash;
  const buildFixture = env.BUILD_TEST_MODE === 'true';
  const allowed = buildFixture
    ? origin.protocol === 'http:' && ['127.0.0.1', 'localhost', '[::1]'].includes(origin.hostname)
    : origin.origin === LIVE_ORIGIN;
  if (!plainOrigin || !allowed) {
    throw new Error(buildFixture
      ? 'Live build fixtures require a loopback HTTP API_BACKEND_URL.'
      : 'Live API_BACKEND_URL must be https://midiametal.com.');
  }
  return origin.origin;
}

export function getApiBase(_requestUrl?: URL | string): string {
  if (typeof window !== 'undefined') return '/api';
  const env = typeof process !== 'undefined' ? process.env : {};
  return `${resolveLiveApiOrigin(env)}/api`;
}
