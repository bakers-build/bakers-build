// What the inline checks of token-discipline.sh and data-display-components.sh share. Run directly,
// it only proves that the YAML parser loads, so a missing one fails both suites once and loud.
import { existsSync, readdirSync, readFileSync } from 'node:fs'
import { createRequire } from 'node:module'

const theme = createRequire(new URL('../../web/themes/custom/bb_theme/package.json', import.meta.url))
const yaml = createRequire(theme.resolve('storybook-addon-designbook'))('yaml')

export const read = path => readFileSync(path, 'utf8')
/** A YAML 1.1 document, as Drupal reads it; an empty one is an empty object. */
export const load = path => yaml.parse(read(path), { version: '1.1' }) ?? {}

/** Report one violation; the check fails and goes on to the next. */
export function fail(message) {
  console.log(`  ${message}`)
  process.exitCode = 1
}

/** Names as `['a', 'b']`, sorted. */
export const names = values => `[${[...values].sort().map(name => `'${name}'`).join(', ')}]`
export const isObject = value => typeof value === 'object' && value !== null && !Array.isArray(value)
/** The entries of a list, or the keys of a mapping. */
export const entries = value => Array.isArray(value) ? value : Object.keys(value ?? {})
export const isFilled = value => typeof value === 'object' ? entries(value).length > 0 : Boolean(value)
/** The visible names in a directory with this suffix, sorted; none for a missing one, which the enumeration checks report. */
export const list = (directory, suffix = '') => (existsSync(directory) ? readdirSync(directory) : []).filter(name => !name.startsWith('.') && name.endsWith(suffix)).sort()

/** Call `visit` for every mapping inside a parsed document, outermost first. */
export function walk(node, visit) {
  if (isObject(node)) visit(node)
  if (typeof node === 'object' && node !== null) for (const value of Object.values(node)) walk(value, visit)
}

/** Blank Twig comments, keeping line numbers true. */
export const withoutTwigComments = text => text.replace(/\{#.*?#\}/gs, comment => '\n'.repeat(comment.split('\n').length - 1))
