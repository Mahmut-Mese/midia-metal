import guidance from '@/data/page-guidance.json';

// Only for public content that has no equivalent field in the editor.
interface PageGuidance {
  title?: string;
  description?: string;
  heading?: string;
  intro?: string;
  subheading?: string;
  text?: string;
  links?: { label: string; href: string }[];
  pagination?: string;
  label?: string;
  link?: string;
  href?: string;
}

const pages: Record<string, PageGuidance> = guidance;

export function guidanceFor(path: string): PageGuidance | undefined {
  return pages[path];
}
