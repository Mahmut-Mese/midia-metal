import { getImage } from 'astro:assets';
import { getApiBase } from '@/lib/api-base';
import { normalizeMediaUrl } from './media';

/** Generate responsive URLs on the server. The original remains the fallback and lightbox image. */
export async function catalogueSrcSets(sources: unknown[]): Promise<Record<string, string>> {
  const origin = new URL(getApiBase(), import.meta.env.SITE).origin;
  const result: Record<string, string> = {};
  const paths = new Set(sources.map(source => normalizeMediaUrl(source, '')));

  await Promise.all([...paths].map(async path => {
    if (!/^\/(?:storage\/uploads|images)\/[\w./-]+\.(?:png|jpe?g|webp)(?:\?v=[\w.-]+)?$/i.test(path) || path.includes('..')) return;
    const src = new URL(path, origin).href;
    const image = await getImage({
      src, width: 800, height: 800, fit: 'contain', format: 'webp', quality: 82,
      widths: [96, 192, 384, 640, 800],
    });
    // An unconfigured image origin is returned unchanged by Astro.
    if (image.src !== src) result[path] = image.srcSet.attribute;
  }));
  return result;
}
