import type { APIRoute } from 'astro';
import { getApiBase } from '@/lib/api-base';
import { DEFAULT_SITE_NAME, stripHtml, truncateText } from '@/lib/seo';

export const prerender = false;

type Entry = { title?: string; name?: string; slug?: string; excerpt?: string; description?: string; category?: { name?: string } | null };

/** One line of Markdown text: no line breaks, no link syntax that could break the list. */
const line = (value: unknown, max = 160) => truncateText(
  stripHtml(String(value ?? ''))
    .replace(/(^|\s)#{1,6}\s+/g, '$1')
    .replace(/\*{1,3}|`/g, '')
    .replace(/[[\]]/g, '')
    .replace(/\s+/g, ' ')
    .trim(),
  max,
);

async function getJson<T>(path: string): Promise<T> {
  const response = await fetch(`${getApiBase()}${path}`, { signal: AbortSignal.timeout(15000), headers: { Accept: 'application/json' } });
  if (!response.ok) throw new Error(`${path}: ${response.status}`);
  return response.json() as Promise<T>;
}

const list = (value: unknown): Entry[] => {
  const rows = Array.isArray(value) ? value : (value as { data?: unknown })?.data;
  return Array.isArray(rows) ? rows.filter((row): row is Entry => Boolean(row && typeof row === 'object' && (row as Entry).slug)) : [];
};

/**
 * llms.txt: a plain Markdown map of the site for AI assistants and agents (https://llmstxt.org).
 * Generated from the live catalogue on each request so it cannot drift from the pages it links to.
 */
export const GET: APIRoute = async ({ site }) => {
  try {
    const origin = (site || new URL('https://midiametal.com')).origin;
    const [settingsRows, services, categories, products, posts, projects] = await Promise.all([
      getJson<Array<{ key: string; value: string | null }>>('/v1/settings'),
      getJson<unknown>('/v1/services'),
      getJson<unknown>('/v1/product-categories'),
      getJson<unknown>('/v1/products?per_page=500'),
      getJson<unknown>('/v1/blog?per_page=100'),
      getJson<unknown>('/v1/portfolio'),
    ]);
    const settings = Object.fromEntries((Array.isArray(settingsRows) ? settingsRows : []).map(row => [row.key, row.value ?? '']));
    const value = (key: string) => String(settings[key] || '').trim();
    const name = value('site_name') || DEFAULT_SITE_NAME;
    const summary = line(value('meta_description') || 'Commercial kitchen equipment, stainless steel fabrication, ventilation systems and canopy installation from a London workshop.', 400);
    const link = (title: unknown, path: string, note?: unknown) => {
      const text = line(note, 200);
      return `- [${line(title, 120)}](${origin}${path})${text ? `: ${text}` : ''}`;
    };
    const section = (heading: string, rows: string[]) => (rows.length ? [`## ${heading}`, '', ...rows, ''] : []);

    const contact = [
      value('contact_address') && `- Workshop: ${line(value('contact_address'), 200)}`,
      value('contact_phone') && `- Phone: ${line(value('contact_phone'), 40)}`,
      value('contact_email') && `- Email: ${line(value('contact_email'), 120)}`,
      value('footer_working_hours') && `- Opening hours: ${line(value('footer_working_hours').replace(/\n+/g, '; '), 200)}`,
      `- [Contact page](${origin}/contact)`,
      `- [Request a quotation](${origin}/get-a-quote)`,
    ].filter(Boolean) as string[];

    const body = [
      `# ${line(name, 120)}`,
      '',
      `> ${summary}`,
      '',
      ...section('Services', list(services).map(row => link(row.title, `/services/${encodeURIComponent(row.slug!)}`, row.excerpt))),
      ...section('Shop categories', list(categories).map(row => link(row.name, `/shop/category/${encodeURIComponent(row.slug!)}`, row.description))),
      ...section('Products', list(products).map(row => link(row.name, `/shop/${encodeURIComponent(row.slug!)}`, row.category?.name))),
      ...section('Guides', list(posts).map(row => link(row.title, `/blog/${encodeURIComponent(row.slug!)}`, row.excerpt))),
      ...section('Projects', list(projects).map(row => link(row.title, `/portfolio/${encodeURIComponent(row.slug!)}`, row.description))),
      ...section('Contact', contact),
      ...section('Optional', [
        `- [Frequently asked questions](${origin}/faq)`,
        `- [Returns and refunds](${origin}/returns-policy)`,
        `- [About](${origin}/about)`,
      ]),
    ].join('\n');

    return new Response(body, {
      headers: { 'Content-Type': 'text/plain; charset=utf-8', 'Cache-Control': 'public, max-age=300' },
    });
  } catch {
    return new Response('llms.txt temporarily unavailable', { status: 503, headers: { 'Content-Type': 'text/plain; charset=utf-8', 'Cache-Control': 'no-store' } });
  }
};
