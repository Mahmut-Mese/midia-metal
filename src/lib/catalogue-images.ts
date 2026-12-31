import { getImage } from 'astro:assets';
import { getApiBase } from '@/lib/api-base';
import { normalizeMediaUrl } from './media';

const sizes = {
  product: { width: 800, height: 800, widths: [96, 192, 384, 640, 800] },
  card: { width: 800, height: 800, widths: [256, 384, 640, 800] },
  cover: { width: 1600, height: 1600, widths: [480, 800, 1200, 1600] },
};

/** Generate responsive URLs on the server. The original remains the fallback and lightbox image. */
export async function catalogueSrcSets(sources: unknown[], preset: keyof typeof sizes = 'product'): Promise<Record<string, string>> {
  const origin = new URL(getApiBase(), import.meta.env.SITE).origin;
  const result: Record<string, string> = {};
  const paths = new Set(sources.map(source => normalizeMediaUrl(source, '')));

  await Promise.all([...paths].map(async path => {
    if (!/^\/(?:storage\/uploads|images)\/[\w./-]+\.(?:png|jpe?g|webp)(?:\?v=[\w.-]+)?$/i.test(path) || path.includes('..')) return;
    const src = new URL(path, origin).href;
    const image = await getImage({
      // Preserve the full photograph. Category covers crop to the layout in CSS.
      src, ...sizes[preset], fit: 'contain', format: 'webp', quality: 82,
    });
    // An unconfigured image origin is returned unchanged by Astro.
    if (image.src !== src) result[path] = image.srcSet.attribute;
  }));
  return result;
}
