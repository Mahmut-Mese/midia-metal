import { publicServiceExcerpt } from '@/lib/public-html';
import type { APIRoute } from 'astro';
import { getApiBase } from '@/lib/api-base';
import { fetchPublicList, fetchPublicPage } from '@/lib/public-api';
import { DEFAULT_SITE_NAME, stripHtml, truncateText } from '@/lib/seo';

export const prerender = false;

type Entry = { id: number; title?: string; name?: string; slug?: string | null; excerpt?: string; description?: string; category?: { name?: string } | null };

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

async function allPages(endpoint: string): Promise<Entry[]> {
  const url = new URL(endpoint);
  const first = await fetchPublicPage<Entry>(url.href);
  const rows = [...first.data];
  for (let page = 2; page <= first.last_page; page++) {
    url.searchParams.set('page', String(page));
    rows.push(...(await fetchPublicPage<Entry>(url.href)).data);
  }
  return rows;
}

/**
 * llms.txt: a plain Markdown map of the site for AI assistants and agents (https://llmstxt.org).
 * Generated from the live catalogue on each request so it cannot drift from the pages it links to.
 */
export const GET: APIRoute = async ({ site }) => {
  try {
    const origin = (site || new URL('https://midiametal.com')).origin;
    const api = `${getApiBase()}/v1`;
    const [settingsRows, services, categories, products, posts, projects] = await Promise.all([
      fetchPublicList<{ key: string; value: string | null }>(`${api}/settings`),
      fetchPublicList<Entry>(`${api}/services`),
      fetchPublicList<Entry>(`${api}/product-categories`),
      allPages(`${api}/products?per_page=500`),
      allPages(`${api}/blog`),
      fetchPublicList<Entry>(`${api}/portfolio`),
    ]);
    const settings = Object.fromEntries(settingsRows.map(row => [row.key, row.value ?? '']));
    const value = (key: string) => String(settings[key] || '').trim();
    const name = value('site_name') || DEFAULT_SITE_NAME;
    const summary = line(value('meta_description') || 'Commercial kitchen equipment, stainless steel fabrication, ventilation systems and canopy installation from a London workshop.', 400);
    const link = (title: unknown, path: string, note?: unknown) => {
      const text = line(note, 200);
      return `- [${line(title, 120)}](${origin}${path})${text ? `: ${text}` : ''}`;
    };
    const section = (heading: string, rows: string[]) => (rows.length ? [`## ${heading}`, '', ...rows, ''] : []);
    const segment = (row: Entry) => encodeURIComponent(String(row.slug || row.id)).replace(/[()]/g, c => c === '(' ? '%28' : '%29');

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
      ...section('Services', services.map(row => link(row.title, `/services/${segment(row)}`, publicServiceExcerpt(row.excerpt)))),
      ...section('Shop categories', categories.filter(row => row.slug).map(row => link(row.name, `/shop/category/${segment(row)}`, row.description))),
      ...section('Products', products.map(row => link(row.name, `/shop/${segment(row)}`, row.category?.name))),
      ...section('Guides', posts.map(row => link(row.title, `/blog/${segment(row)}`, row.excerpt))),
      ...section('Projects', projects.map(row => link(row.title, `/portfolio/${segment(row)}`, row.description))),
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
