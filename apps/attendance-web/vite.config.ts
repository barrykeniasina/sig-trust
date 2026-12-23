import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { defineConfig, type Plugin } from 'vite';
import react from '@vitejs/plugin-react';

// Branding files in public/ keep fixed names (scripts/build-branding.py writes them), so
// their URLs carry a content hash: a new logo gets a new URL and no browser or Cloudflare
// cache can keep showing the old one.
const version = (file: string) => createHash('sha256').update(readFileSync(`public/${file}`)).digest('hex').slice(0, 10);
const LOGO_URL = `/attendance/sig-time-logo.png?v=${version('sig-time-logo.png')}`;
const IDENTITY_LOGO_URL = `/attendance/sig-identity-logo.png?v=${version('sig-identity-logo.png')}`;
const FAVICON_URL = `/attendance/favicon.ico?v=${version('favicon.ico')}`;

const brandingUrls = (): Plugin => ({
  name: 'sig-branding-urls',
  transformIndexHtml: (html) => html.replace('/attendance/favicon.ico', FAVICON_URL),
});

// Served under https://localhost:9443/attendance/ by the SIG gateway.
export default defineConfig({
  base: '/attendance/',
  plugins: [react(), brandingUrls()],
  define: { __LOGO_URL__: JSON.stringify(LOGO_URL), __IDENTITY_LOGO_URL__: JSON.stringify(IDENTITY_LOGO_URL) },
  build: { sourcemap: false, assetsInlineLimit: 0 },
});
