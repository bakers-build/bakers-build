// What the inline checks of token-discipline.sh and data-display-components.sh share. Run directly,
// it only proves that the YAML parser loads, so a missing one fails both suites once and loud.
import { existsSync, readdirSync, readFileSync } from 'node:fs'
import { createRequire } from 'node:module'

const theme = createRequire(new URL('../../web/themes/custom/bb_theme/package.json', import.meta.url))
const yaml = createRequire(theme.resolve('storybook-addon-designbook'))('yaml')

/** The text of a file; invalid UTF-8 throws. */
export const read = path => new TextDecoder('utf-8', { fatal: true, ignoreBOM: true }).decode(readFileSync(path))
/** The mapping a YAML 1.1 document holds, as Drupal reads it; an unknown tag throws, where `yaml` only warns. */
export function load(path) {
  const document = yaml.parseDocument(read(path), { version: '1.1' })
  const [problem] = [...document.errors, ...document.warnings]
  if (problem) throw new Error(`${path}: ${problem.message}`)
  return mapping(document.toJS(), path)
}

/** Report one violation; the check fails and goes on to the next. */
export function fail(message) {
  console.log(`  ${message}`)
  process.exitCode = 1
}

/** Names as `['a', 'b']`, sorted. */
export const names = values => `[${[...values].sort().map(name => `'${name}'`).join(', ')}]`
export const isObject = value => typeof value === 'object' && value !== null && !Array.isArray(value)
/** A mapping, or an empty one for an empty value. Anything else throws: read as a mapping, it would hide what it holds. */
export function mapping(value, name) {
  if (isObject(value)) return value
  if (isFilled(value)) throw new Error(`${name} is not a mapping`)
  return {}
}
/** The bundle names of one entity type in the data model, which declares at least an empty list or mapping. */
export function bundlesOf(type, bundles) {
  if (typeof bundles !== 'object' || bundles === null) throw new Error(`data-model.yml: ${type} declares no bundles`)
  return entries(bundles)
}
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
