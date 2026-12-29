// node tests/contract/threshold-chart.mjs
// The recorded line changes colour exactly where it crosses the limit, so the
// crossing has to be a point of its own. A value equal to the limit is not over.
// The end label covers what is behind it, so it must not sit on
// the limit's line, the recorded line or the limit's label.
import assert from 'node:assert/strict'

globalThis.Drupal = { behaviors: {} }
const { endLabelPosition, splitAtLimit } = await import('../../web/themes/custom/bb_theme/components/threshold-chart/threshold-chart.src.js')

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

// A plot from 40 to 640, the limit at height 100 and its label ending at 140.
const label = (y, at = {}) => endLabelPosition({ x: 640, y, width: 110, plotLeft: 40, limitY: 100, limitRight: 140, ...at })
const early = { x: 200 }

assert.deepEqual(label(109), { left: 530, bottom: 94 }, 'just below the limit: above its line')
assert.deepEqual(label(109, { limitRight: undefined }), { left: 530, bottom: 94 }, 'just below a limit without a label')
assert.deepEqual(label(118, early), { left: 90, bottom: 80 }, 'just below the limit, its label in the way: above that label')
assert.deepEqual(label(118, { limitRight: 560 }), { left: 530, bottom: 80 }, 'the same at the right edge, with a wide limit label')
assert.deepEqual(label(103, { limitRight: 560 }), { left: 530, bottom: 80 }, 'labels colliding at the right edge')
assert.deepEqual(label(102, { limitRight: 528 }), { left: 530, bottom: 80 }, 'labels whose boxes touch, not their texts')
assert.deepEqual(label(109, early), { left: 90, bottom: 80 }, 'labels colliding below the limit')
assert.deepEqual(label(90, early), { left: 90, bottom: 80 }, 'labels colliding above the limit')
assert.deepEqual(label(200), { left: 530, bottom: 194 }, 'well below the limit')
assert.deepEqual(label(200, early), { left: 90, bottom: 194 }, 'well below the limit, under its label')
assert.deepEqual(label(102), { left: 530, bottom: 96 }, 'almost at the limit: already above its line')
assert.deepEqual(label(60), { left: 530, bottom: 54 }, 'above the limit')
assert.deepEqual(label(109, { limitY: NaN, limitRight: undefined }), { left: 530, bottom: 103 }, 'no limit')
assert.deepEqual(label(200, { x: 60 }), { left: 40, bottom: 194 }, 'never left of the plot')
