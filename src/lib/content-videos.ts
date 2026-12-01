export interface ContentVideo {
  url: string;
  title?: string | null;
}

export const MAX_CONTENT_VIDEOS = 20;

export type ResolvedContentVideo = { kind: 'file' | 'embed'; src: string };

const youtubeHosts = new Set([
  'youtube.com', 'www.youtube.com', 'm.youtube.com',
  'youtube-nocookie.com', 'www.youtube-nocookie.com',
]);
const youtubeShortHosts = new Set(['youtu.be', 'www.youtu.be']);
const vimeoHosts = new Set(['vimeo.com', 'www.vimeo.com', 'player.vimeo.com']);
const fileExtension = /\.(mp4|webm|ogv)$/i;

/** Resolve only playable video files and known providers, never arbitrary iframe URLs. */
export function resolveContentVideo(value: string): ResolvedContentVideo | null {
  // eslint-disable-next-line no-control-regex -- Reject controls before URL parsing can silently remove them.
  if (typeof value !== 'string' || /[\u0000-\u001f\u007f\\]/.test(value)) return null;
  const source = value.trim();
  if (!source || source.length > 2048 || source.includes(' ') || source.startsWith('//')) return null;

  if (source.startsWith('/')) {
    const url = new URL(source, 'https://content.invalid');
    return fileExtension.test(url.pathname) ? { kind: 'file', src: source } : null;
  }

  if (!/^https?:\/\/[^/]/i.test(source)) return null;

  let url: URL;
  try {
    url = new URL(source);
  } catch {
    return null;
  }
  if (!url.hostname || url.username || url.password) return null;

  if (youtubeHosts.has(url.hostname) || youtubeShortHosts.has(url.hostname)) {
    if (url.port) return null;
    const id = youtubeShortHosts.has(url.hostname)
      ? url.pathname.match(/^\/([A-Za-z0-9_-]{11})\/?$/)?.[1]
      : url.pathname === '/watch'
        ? url.searchParams.get('v')
        : url.pathname.match(/^\/(?:embed|shorts)\/([A-Za-z0-9_-]{11})\/?$/)?.[1];
    return id && /^[A-Za-z0-9_-]{11}$/.test(id)
      ? { kind: 'embed', src: `https://www.youtube-nocookie.com/embed/${id}` }
      : null;
  }

  if (vimeoHosts.has(url.hostname)) {
    if (url.port) return null;
    const id = url.hostname === 'player.vimeo.com'
      ? url.pathname.match(/^\/video\/(\d+)\/?$/)?.[1]
      : url.pathname.match(/^\/(\d+)\/?$/)?.[1];
    if (!id) return null;
    const hash = url.searchParams.get('h');
    if (hash !== null && !/^[A-Za-z0-9]+$/.test(hash)) return null;
    return { kind: 'embed', src: `https://player.vimeo.com/video/${id}${hash ? `?h=${hash}` : ''}` };
  }

  return fileExtension.test(url.pathname) ? { kind: 'file', src: url.href } : null;
}
