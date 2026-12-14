import { fileURLToPath } from 'node:url';
import { defineConfig } from 'astro/config';
import sitemap from '@astrojs/sitemap';
import baseConfig from '../../../astro.config.mjs';

const liveOrigin = 'https://midiametal.com';

export default defineConfig({
  ...baseConfig,
  site: liveOrigin,
  output: 'server',
  image: {
    domains: ['midiametal.com'],
    remotePatterns: [{ protocol: 'https', hostname: 'midiametal.com' }],
  },
  integrations: [
    ...baseConfig.integrations.map(integration => integration.name === '@astrojs/sitemap'
      ? sitemap({
          serialize: entry => ({ ...entry, url: new URL(entry.url).pathname === '/' ? entry.url : entry.url.replace(/\/$/, '') }),
          customSitemaps: [`${liveOrigin}/sitemap-content.xml`],
          filter: page => !/\/(?:admin|login|register|forgot-password|reset-password|account|cart|checkout|payment|thank-you)(?:\/|$)/.test(new URL(page).pathname)
            && !page.includes('/sitemap-content.xml'),
        })
      : integration),
    {
      name: 'live-public-pages-render-at-request-time',
      hooks: {
        'astro:route:setup': ({ route }) => {
          // Public layouts read settings, even on otherwise static pages. Only the
          // independent admin shell is prerendered; builds need no deployed API.
          if (route.component.startsWith('src/pages/') && !route.component.startsWith('src/pages/admin/')) {
            route.prerender = false;
          }
        },
      },
    },
  ],
  vite: {
    ...baseConfig.vite,
    define: {
      ...baseConfig.vite?.define,
      // Only this server build may opt in through its private runtime environment.
      'import.meta.env.MIDIA_LIVE_BUILD': 'true',
      'import.meta.env.PUBLIC_API_URL': JSON.stringify('/api'),
    },
    resolve: {
      ...baseConfig.vite.resolve,
      alias: {
        '@/lib/api-base': fileURLToPath(new URL('./api-base.ts', import.meta.url)),
        ...baseConfig.vite.resolve.alias,
      },
    },
    // The public webserver owns PHP dispatch; do not inherit the development proxy.
    server: { ...baseConfig.vite.server, proxy: {} },
  },
});
