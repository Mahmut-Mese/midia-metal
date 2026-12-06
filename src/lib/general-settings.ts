import type { SettingsSection, SiteSetting } from '@/types/settings';
import { normalizeMediaUrl } from './media';

export type PublicSetting = { key?: string; value?: unknown; type?: string };

/** Resolve uploaded images on the current site for both server rendering and client refreshes. */
export function publicSettingValues(rows: PublicSetting[]): Record<string, string> {
  const values: Record<string, string> = {};
  for (const { key, value, type } of rows) {
    if (key && value !== undefined) {
      values[key] = type === 'image' ? normalizeMediaUrl(value, '') : String(value ?? '');
    }
  }
  return values;
}

export const LEGACY_GENERAL_KEYS = new Set(['company_name', 'company_email', 'company_phone', 'company_address', 'services_hero_phone', 'nav_faq']);

export const GENERAL_SECTIONS: SettingsSection[] = [
  { id: 'company', title: 'Company & contact details', description: 'Manage your company name, email, phone numbers and address. The Contact page shows the landline first, then the mobile number.', keys: ['site_name', 'contact_email', 'contact_phone', 'contact_mobile', 'contact_address', 'contact_map_url'] },
  { id: 'branding', title: 'Site logo', description: 'Upload or replace the logo used across the website.', keys: ['site_logo'] },
  { id: 'social', title: 'Social media', description: 'Profile links used in the menu and footer.', keys: ['social_facebook', 'social_twitter', 'social_tiktok', 'social_instagram'] },
  { id: 'identity', title: 'Business identity for search and AI answers', description: 'Used only in the machine-readable company details that search engines and AI assistants read. Leave a field empty if you are not sure; empty fields are left out.', keys: ['business_legal_name', 'business_alternate_names', 'business_company_number', 'business_area_served', 'business_profile_urls'] },
  { id: 'hours', title: 'Working hours', description: 'Opening hours displayed in the footer.', keys: ['footer_working_hours'] },
  { id: 'navigation', title: 'Navigation labels', description: 'Keep or customise the names shown in the main menu and footer.', keys: ['header_nav_home', 'header_nav_services', 'header_nav_about', 'header_nav_portfolio', 'header_nav_blog', 'header_nav_shop', 'header_nav_contact', 'footer_nav_home', 'footer_nav_services', 'footer_nav_about', 'footer_nav_shop', 'footer_nav_contact'] },
  { id: 'footer', title: 'Footer text & headings', description: 'Copyright text and section headings. {{site_name}} follows the company name above.', keys: ['footer_text', 'footer_label_office', 'footer_label_links', 'footer_label_working_hours', 'footer_label_get_in_touch', 'footer_label_info'] },
  { id: 'policy-links', title: 'Policy links', description: 'The link labels displayed in the footer. Policy content is managed in Legal.', keys: ['footer_info_privacy', 'footer_info_terms', 'footer_info_cookies', 'footer_info_returns', 'footer_info_faq'] },
];

export const GENERAL_LABELS: Record<string, string> = {
  site_name: 'Company / site name', contact_email: 'Contact email', contact_phone: 'Landline phone number', contact_mobile: 'Mobile phone number',
  contact_address: 'Factory address', contact_map_url: 'Location map URL', site_logo: 'Site logo',
  social_facebook: 'Facebook profile URL', social_twitter: 'X / Twitter profile URL', social_tiktok: 'TikTok profile URL', social_instagram: 'Instagram profile URL',
  business_legal_name: 'Legal company name (e.g. as registered at Companies House)', business_alternate_names: 'Other names customers use (comma separated)',
  business_company_number: 'Companies House company number', business_area_served: 'Area served (e.g. London and the South East)',
  business_profile_urls: 'Official profile links: Google Business Profile, LinkedIn, Companies House (one per line)',
  footer_working_hours: 'Working hours', footer_text: 'Copyright text', footer_label_office: 'Factory heading',
  footer_label_links: 'Navigation heading', footer_label_working_hours: 'Working hours heading', footer_label_get_in_touch: 'Social media heading', footer_label_info: 'Information heading',
  footer_info_privacy: 'Privacy policy link', footer_info_terms: 'Terms & conditions link', footer_info_cookies: 'Cookie policy link', footer_info_returns: 'Returns & refunds link', footer_info_faq: 'FAQ link',
};
for (const [key, label] of Object.entries({ home: 'Home', services: 'Services', about: 'About Us', portfolio: 'Portfolio', blog: 'Blog', shop: 'Shop', contact: 'Contact' })) {
  GENERAL_LABELS[`header_nav_${key}`] = `Main menu — ${label}`;
  GENERAL_LABELS[`footer_nav_${key}`] = `Footer menu — ${label}`;
}

export function generalSettingGroup(setting: SiteSetting): string {
  return ['header', 'footer'].includes(setting.group || '') || setting.key === 'contact_map_url' ? 'general' : setting.group || 'general';
}

/** Submit only edited fields in the selected section, preserving other editors' changes. */
export function changedSettings(settings: SiteSetting[], saved: Record<string, string>): Record<string, string> {
  return Object.fromEntries(settings.filter(s => !LEGACY_GENERAL_KEYS.has(s.key) && s.value !== saved[s.key]).map(s => [s.key, s.value ?? '']));
}
