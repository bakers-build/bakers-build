// node tests/contract/threshold-chart.mjs
// The recorded line changes colour exactly where it crosses the limit, so the
// crossing has to be a point of its own. A value equal to the limit is not over.
import assert from 'node:assert/strict'

globalThis.Drupal = { behaviors: {} }
const { splitAtLimit } = await import('../../web/themes/custom/bb_theme/components/threshold-chart/threshold-chart.src.js')

const day = (n) => Date.UTC(2026, 0, 1) + (n - 1) * 864e5
const points = (...values) => values.map((value, i) => ({ at: `2026-01-0${i + 1}`, value }))
const plain = (...values) => values.map((y, i) => ({ x: day(i + 1), y }))

assert.deepEqual(splitAtLimit(points(0, 20), 10), [{ x: day(1), y: 0 }, { x: day(1.5), y: 10 }, { x: day(2), y: 20 }], 'crossing up')
assert.deepEqual(splitAtLimit(points(40, 0), 10), [{ x: day(1), y: 40 }, { x: day(1.75), y: 10 }, { x: day(2), y: 0 }], 'crossing down')
assert.deepEqual(splitAtLimit(points(0, 10, 20), 10), plain(0, 10, 20), 'a point on the limit is the crossing')
assert.deepEqual(splitAtLimit(points(0, 10, 0), 10), plain(0, 10, 0), 'touching the limit')
assert.deepEqual(splitAtLimit(points(0, 5), 10), plain(0, 5), 'never over')
assert.deepEqual(splitAtLimit(points(11, 15), 10), plain(11, 15), 'always over')
assert.deepEqual(splitAtLimit(points(0, 20)), plain(0, 20), 'no limit')
assert.deepEqual(splitAtLimit(points(-5, 5), 0), [{ x: day(1), y: -5 }, { x: day(1.5), y: 0 }, { x: day(2), y: 5 }], 'a limit of 0 is a limit')
assert.deepEqual(splitAtLimit(points(20), 10), plain(20), 'one point')
assert.deepEqual(splitAtLimit([], 10), [], 'no points')
