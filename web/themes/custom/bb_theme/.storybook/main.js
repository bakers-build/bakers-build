import { join } from 'node:path'
import { cwd } from 'node:process'
import tailwindcss from '@tailwindcss/vite'

// Stories name sample pictures by the URL of a placeholder service. Inline them as SVG of the same
// size, so that they show without network: placehold.co with its colours and text, picsum.photos grey.
const placeholder = (width, height, background = 'dddddd', color = '999999', text = '') =>
  `data:image/svg+xml,${encodeURIComponent(
    `<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}"><rect width="100%" height="100%" fill="#${background}"/><text x="50%" y="50%" fill="#${color}" font-family="sans-serif" font-weight="bold" font-size="${height / 4}" text-anchor="middle" dominant-baseline="central">${text.replaceAll('+', ' ')}</text></svg>`,
  )}`
const inlinePlaceholders = {
  name: 'bb-inline-placeholders',
  enforce: 'post',
  transform(code) {
    const inlined = code
      .replace(
        /https:\/\/placehold\.co\/(\d+)x(\d+)(?:\/(\w+)\/(\w+))?(?:[./]png)?(?:\?text=([\w+.-]*))?/g,
        (url, ...parts) => placeholder(...parts.slice(0, 5)),
      )
      .replace(/https:\/\/picsum\.photos\/(?:seed\/[\w-]+\/)?(\d+)\/(\d+)/g, (url, width, height) => placeholder(width, height))
    return inlined === code ? null : { code: inlined, map: null }
  },
}

/** @type { import('@storybook/html-vite').StorybookConfig } */
const config = {
  stories: ['../components/**/*.component.yml'],
  // Serve the built theme assets (icon sprite etc.) at the same URL Drupal uses,
  // so the Storybook icon() preview resolves the same sprite as Drupal.
  staticDirs: [
    { from: '../dist', to: '/themes/custom/bb_theme/dist' },
    { from: '../logo.svg', to: '/themes/custom/bb_theme/logo.svg' },
    { from: '../logo-wordmark.svg', to: '/themes/custom/bb_theme/logo-wordmark.svg' },
    { from: '../logo-wordmark-steam.svg', to: '/themes/custom/bb_theme/logo-wordmark-steam.svg' },
    { from: '../node_modules/@drupal/once/dist', to: '/vendor/drupal-once' },
  ],
  addons: [
    '@storybook/addon-docs',
    // Toolbar for the Designbook theme global (light, cozy, dark) that preview.js maps to data-mode.
    '@storybook/addon-themes',
    { name: 'storybook-addon-designbook' },
    {
      name: 'storybook-addon-sdc',
      options: {
        sdcStorybookOptions: {
          useBasicArgsForStories: false,
          twigLib: 'twing',
          namespace: 'bb_theme',
          // Replaces the addon's CDN defaults: Storybook must run without network.
          dependencyMap: {
            'core/once': [{ type: 'js', url: '/vendor/drupal-once/once.min.js' }],
            // preview-head.html defines Drupal and drupalSettings; preview.js imports hidden.module.css.
            'core/drupal': [],
            'core/drupalSettings': [],
            'system/base/hidden': [],
          },
        },
        vitePluginTwingDrupalOptions: {
          hooks: join(cwd(), '.storybook/twing-hooks.js'),
          namespaces: {
            bb_theme: ['../components'],
          },
        },
      },
    },
  ],
  // `true` accepts any Host header — needed so a tunnel hostname (cloudflared, ngrok, …) can
  // reach the dev server for a remote preview. Storybook's own host check is separate from
  // Vite's `server.allowedHosts` and lives here.
  core: { builder: { name: '@storybook/builder-vite' }, allowedHosts: true },
  framework: { name: '@storybook/html-vite', options: {} },
  async viteFinal(config) {
    const { mergeConfig } = await import('vite')
    return mergeConfig(config, {
      plugins: [tailwindcss(), inlinePlaceholders],
    })
  },
}
export default config
