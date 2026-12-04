import { defineConfigWithTheme, type DefaultTheme, type HeadConfig } from 'vitepress'
import { withMermaid } from 'vitepress-plugin-mermaid'
import tailwindcss from '@tailwindcss/vite'
import postcssConfig from '../postcss.config.mjs'
import { fileURLToPath } from 'node:url'
import { createRequire } from 'node:module'
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { AREAS, NAV, SIDEBAR, SRC_EXCLUDE } from './manual.mjs'
import { addonOptions, writeMarkdownSources } from './addon-options.mjs'
import { redirectPage } from '../scripts/redirects.mjs'
import { thirdPartyLicenses } from '../scripts/third-party.mjs'
import { REPO_URL } from './theme/landing/copy'
const require = createRequire(import.meta.url)
const vitepressRequire = createRequire(require.resolve('vitepress/package.json'))
const vueRoot = dirname(vitepressRequire.resolve('vue/package.json'))

// The public site is the merge gate's `docs` image (Dockerfile), built with the target
// branch and commit as build args; local builds are identified explicitly.
const { CI_COMMIT_REF_NAME, CI_COMMIT_SHORT_SHA } = process.env
const DOCS_VERSION = CI_COMMIT_SHORT_SHA ? `${CI_COMMIT_REF_NAME} · ${CI_COMMIT_SHORT_SHA}` : 'development'
const SITE_URL = 'https://bakers.build'
const RELEASES_URL = 'https://www.npmjs.com/package/@bakers-build/bakers?activeTab=versions'

// The documentation areas (manual.mjs) feed the sidebar's icon strip and the
// grouped site navigation. `match` is the path
// prefix that marks an area current; the icon keys are theme/components/area-icons.ts.
type Area = { label: string; link: string; icon: string; match?: string; external?: boolean }

// Retained legacy URLs map to canonical pages in routes.json; buildEnd writes
// a one-hop redirect page for each entry. Removed aliases are not guaranteed.
// scripts/check-site.mjs fails the build when an entry chains or dangles.
const LEGACY_ROUTES: Record<string, string> = JSON.parse(
  readFileSync(fileURLToPath(new URL('../routes.json', import.meta.url)), 'utf8'),
)

type BbThemeConfig = DefaultTheme.Config & {
  sidebarAreas: Area[]
  docsVersion: string
  releasesUrl: string
}

export default withMermaid(
  defineConfigWithTheme<BbThemeConfig>({
    srcExclude: SRC_EXCLUDE,
    rewrites: { 'index.md': 'manual.md', 'landing.md': 'index.md' },
    outDir: './.vitepress/dist',
    buildEnd(site) {
      writeMarkdownSources({ srcDir: site.srcDir, outDir: site.outDir, pages: site.pages, rewrite: (page) => site.rewrites.map[page] ?? page })
      for (const [from, to] of Object.entries(LEGACY_ROUTES)) {
        if (from.includes('#')) continue
        const anchors = Object.fromEntries(
          Object.entries(LEGACY_ROUTES)
            .filter(([key]) => key.startsWith(`${from}#`))
            .map(([key, target]) => [key.slice(from.length), target]),
        )
        const file = join(site.outDir, from.endsWith('/') ? `${from.slice(1)}index.html` : `${from.slice(1)}.html`)
        // A source page still at the old path wins; check-site.mjs reports it.
        if (existsSync(file)) continue
        mkdirSync(dirname(file), { recursive: true })
        writeFileSync(file, redirectPage(to, anchors))
      }
    },
    title: 'bakers.build',
    description:
      'bakers.build is an open source, ticket-driven AI software factory: agents turn tickets into reviewed merge requests on your own machines.',
    lang: 'en-US',
    cleanUrls: true,
    // Light only, landing and docs alike: no dark mode, no appearance toggle.
    appearance: false,
    vite: {
      // Keep the theme CSS isolation config explicit.
      css: { postcss: postcssConfig },
      resolve: { alias: { vue: vueRoot } },
      publicDir: fileURLToPath(new URL('../public', import.meta.url)),
      plugins: [tailwindcss(), thirdPartyLicenses()],
    },
    sitemap: {
      // Prod is canonical; the develop docs host is not indexed under its own name.
      hostname: 'https://bakers.build',
    },
    // Search and share metadata on prod's canonical host; scripts/check-site.mjs pins it.
    transformHead({ page, pageData, title, description }) {
      if (pageData.isNotFound) return
      const url = `${SITE_URL}/${page.replace(/(^|\/)index\.md$/, '$1').replace(/\.md$/, '')}`
      const image = `${SITE_URL}/og-image.png`
      const meta = (key: string, name: string, content: string): HeadConfig => ['meta', { [key]: name, content }]
      return [
        ['link', { rel: 'canonical', href: url }],
        meta('property', 'og:type', 'website'),
        meta('property', 'og:site_name', 'bakers.build'),
        meta('property', 'og:locale', page.startsWith('de/') ? 'de_DE' : 'en_US'),
        meta('property', 'og:url', url),
        meta('property', 'og:title', title),
        meta('property', 'og:description', description),
        meta('property', 'og:image', image),
        meta('property', 'og:image:width', '1200'),
        meta('property', 'og:image:height', '630'),
        meta('name', 'twitter:card', 'summary_large_image'),
        meta('name', 'twitter:title', title),
        meta('name', 'twitter:description', description),
        meta('name', 'twitter:image', image),
      ]
    },
    // Code blocks on the landing's ink run-log surface (docs.css).
    markdown: {
      theme: 'github-dark',
      config: (md) => md.use(addonOptions),
    },
    head: [
      ['link', { rel: 'icon', type: 'image/svg+xml', href: '/favicon.svg' }],
      // Google Fonts: preconnect first, then the stylesheet.
      ['link', { rel: 'preconnect', href: 'https://fonts.googleapis.com' }],
      ['link', { rel: 'preconnect', href: 'https://fonts.gstatic.com', crossorigin: '' }],
      // The site's families (the landing's Figma design): display, text and mono.
      [
        'link',
        {
          rel: 'stylesheet',
          href: 'https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,700;12..96,800&family=Spline+Sans:wght@400;600&family=Spline+Sans+Mono:wght@400;500;600&display=swap',
        },
      ],
      // Sets html.landing-page before first paint on / and /de/, so the landing's light
      // chrome applies from the first frame and the docs styles never flash
      // on it. Landing.vue keeps owning the class for client-side route changes.
      [
        'script',
        {},
        "if(/^\\/(de\\/?)?(index(\\.html)?)?$/.test(location.pathname)){document.documentElement.classList.add('landing-page')}",
      ],
    ],
    themeConfig: {
      sidebarAreas: AREAS as Area[],
      docsVersion: DOCS_VERSION,
      releasesUrl: RELEASES_URL,
      // Kept as text for assistive technology; docs.css hides it visually, and
      // theme/index.ts renders the landing's mark and wordmark in its place.
      siteTitle: 'bakers.build',
      outline: { level: [2, 3], label: 'On this page' },
      docFooter: { prev: 'Previous', next: 'Next' },
      // The landing renders NAV beside its own GitHub link, so the repo item joins the docs nav only.
      nav: [...NAV, { text: 'Open source on GitHub', link: REPO_URL }],
      sidebar: SIDEBAR,
      search: {
        provider: 'local',
        options: {
          miniSearch: {
            searchOptions: {
              fuzzy: 0.2,
              prefix: true,
              boost: { title: 4, text: 2, titles: 1 },
            },
          },
          detailedView: true,
        },
      },
    },
    // vitepress-plugin-mermaid: render fenced ```mermaid blocks in Mermaid
    // 11's "neo" look (soft shadow, rounded nodes, thin edges). The colours
    // come from theme/mermaid-theme.ts through BbMermaid.vue, which renders
    // every diagram on the `base` theme.
    mermaid: {
      look: 'neo',
      fontFamily: "'Spline Sans', ui-sans-serif, system-ui, sans-serif",
      fontSize: 15,
    },
    mermaidPlugin: { class: 'mermaid' },
  }),
)
