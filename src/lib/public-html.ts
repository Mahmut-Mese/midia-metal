import { parseFragment, serialize, type DefaultTreeAdapterTypes } from 'parse5';
import { fromParse5 } from 'hast-util-from-parse5';
import type { Root } from 'hast';
import { normalizeMediaUrl } from './media';

/** Parse strings without VFile's node:process import, which opens stdin under Passenger. */
export function parseHtmlFragment(html: string): Root {
  return fromParse5(parseFragment(html, { scriptingEnabled: false })) as Root;
}

/** Keep the template's main heading and resolve imported upload URLs on the site rendering the CMS content. */
export function preparePublicHtml(html: string): string {
  if (!/<(?:h1|img)(?:\s|>)/i.test(html)) return html;
  const fragment = parseFragment(html);
  const pending: DefaultTreeAdapterTypes.ChildNode[] = [...fragment.childNodes];
  let changed = false;
  while (pending.length) {
    const node = pending.pop()!;
    if (!("tagName" in node)) continue;
    if (node.tagName === "h1") {
      node.tagName = node.nodeName = "h2";
      changed = true;
    }
    if (node.tagName === "img") {
      const src = node.attrs.find(attribute => attribute.name === "src");
      if (src && /^(?:(?:https?:)?\/\/|\/?uploads\/|storage\/)/i.test(src.value)) {
        const local = normalizeMediaUrl(src.value, "");
        if (local.startsWith("/storage/") && local !== src.value) {
          src.value = local;
          changed = true;
        }
      }
    }
    pending.push(...node.childNodes);
  }
  return changed ? serialize(fragment) : html;
}

/** Discard standalone import headings, without rewriting legitimate copy. */
export function publicServiceExcerpt(value?: string | null) {
  return (value ?? '').replace(/^\s*3\. Excerpt[ \t]*(?:\r?\n|$)/i, '').trim();
}

export function publicProductDescription(value?: string | null) {
  return (value ?? '').replace(
    /<p>\s*(?:<strong>\s*)?Description section 1 Text\s*(?:<\/strong>\s*)?<\/p>/gi, '',
  ).trim();
}
