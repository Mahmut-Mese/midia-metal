import { parseFragment, serialize, type DefaultTreeAdapterTypes } from 'parse5';
import { fromParse5 } from 'hast-util-from-parse5';
import type { Root } from 'hast';

/** Parse strings without VFile's node:process import, which opens stdin under Passenger. */
export function parseHtmlFragment(html: string): Root {
  return fromParse5(parseFragment(html, { scriptingEnabled: false })) as Root;
}

/** The template owns the page heading. Old CMS documents can contain additional H1 elements. */
export function sectionHeadings(html: string): string {
  if (!/<h1(?:\s|>)/i.test(html)) return html;
  const fragment = parseFragment(html);
  const pending: DefaultTreeAdapterTypes.ChildNode[] = [...fragment.childNodes];
  while (pending.length) {
    const node = pending.pop()!;
    if (!("tagName" in node)) continue;
    if (node.tagName === "h1") node.tagName = node.nodeName = "h2";
    pending.push(...node.childNodes);
  }
  return serialize(fragment);
}
