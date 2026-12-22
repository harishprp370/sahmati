import { defineConfig } from 'vitepress';

const repo = 'https://github.com/harishprp370/sahmati';

// Served from GitHub Pages at https://harishprp370.github.io/sahmati/ by default.
// Set DOCS_BASE=/ when serving from a custom domain.
const base = process.env.DOCS_BASE ?? '/sahmati/';

export default defineConfig({
  title: 'Sahmati',
  description: "Building blocks for India's DPDP Act, inside your Laravel, Node.js or Next.js app: consent, notices, rights requests, retention and breach records.",
  lang: 'en-IN',
  base,
  cleanUrls: true,
  lastUpdated: true,
  head: [
    ['link', { rel: 'icon', href: `${base}favicon.svg`, type: 'image/svg+xml' }],
    ['meta', { name: 'theme-color', content: '#0b6e4f' }],
    ['meta', { property: 'og:title', content: "Sahmati: DPDP Act building blocks for developers" }],
    ['meta', { property: 'og:description', content: 'Open-source consent, notices, rights requests, retention and breach records for Laravel, Node.js and Next.js.' }],
  ],
  themeConfig: {
    logo: '/favicon.svg',
    nav: [
      { text: 'Guide', link: '/guide/introduction', activeMatch: '/guide/' },
      { text: 'Features', link: '/features/consent', activeMatch: '/features/' },
      { text: 'Reference', link: '/reference/http-api', activeMatch: '/reference/' },
      { text: 'DPDP for developers', link: '/guide/dpdp-for-developers' },
      {
        text: 'Packages',
        items: [
          { text: 'sahmati/laravel', link: `${repo}/tree/main/packages/laravel` },
          { text: '@sahmati/node', link: `${repo}/tree/main/packages/node` },
          { text: '@sahmati/next', link: `${repo}/tree/main/packages/next` },
          { text: '@sahmati/widgets', link: `${repo}/tree/main/packages/widgets` },
        ],
      },
    ],
    sidebar: {
      '/guide/': sidebar(),
      '/features/': sidebar(),
      '/reference/': sidebar(),
      '/disclaimer': sidebar(),
    },
    socialLinks: [{ icon: 'github', link: repo }],
    editLink: { pattern: `${repo}/edit/main/docs/:path`, text: 'Suggest a change to this page' },
    search: { provider: 'local' },
    outline: { level: [2, 3] },
    footer: {
      message: `Apache-2.0. Sahmati helps you build DPDP features; it is not legal advice. <a href="${base}disclaimer">Disclaimer</a>`,
      copyright: 'Sahmati contributors',
    },
  },
});

function sidebar() {
  return [
    {
      text: 'Guide',
      items: [
        { text: 'Introduction', link: '/guide/introduction' },
        { text: 'DPDP for developers', link: '/guide/dpdp-for-developers' },
        { text: 'Concepts', link: '/guide/concepts' },
      ],
    },
    {
      text: 'Get started',
      items: [
        { text: 'Laravel', link: '/guide/laravel' },
        { text: 'Node.js and Express', link: '/guide/node' },
        { text: 'Next.js', link: '/guide/next' },
      ],
    },
    {
      text: 'Features',
      items: [
        { text: 'Purposes and notices', link: '/features/notices' },
        { text: 'Consent', link: '/features/consent' },
        { text: 'Children and guardians', link: '/features/children' },
        { text: 'Personal data', link: '/features/personal-data' },
        { text: 'Rights requests', link: '/features/rights-requests' },
        { text: 'Logs, holds and retention', link: '/features/retention' },
        { text: 'Breaches', link: '/features/breaches' },
        { text: 'Re-notice existing users', link: '/features/re-notice' },
        { text: 'Processors', link: '/features/processors' },
        { text: 'Ready-made UI', link: '/features/ui' },
        { text: 'Security', link: '/features/security' },
      ],
    },
    {
      text: 'Reference',
      items: [
        { text: 'HTTP API', link: '/reference/http-api' },
        { text: 'Events', link: '/reference/events' },
        { text: 'Configuration', link: '/reference/config' },
        { text: 'Behaviour rules and errors', link: '/reference/behaviour' },
        { text: 'Data model', link: '/reference/data-model' },
        { text: 'Spec and conformance', link: '/reference/spec' },
      ],
    },
    { text: 'Disclaimer', link: '/disclaimer' },
  ];
}
