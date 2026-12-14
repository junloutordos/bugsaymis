import test from 'node:test'
import assert from 'node:assert/strict'
import { dotsFor, layout, sourcesFrom } from '../../resources/js/Utils/cloudFlow.js'

const place = (key, staff, extra = {}) => ({ key, label: `${key}, Caraga`, campus: key === 'campus', staff, students: 0, parents: 0, devices: {}, ...extra })

test('more people means more dots, within a limit; nobody means none', () => {
  assert.equal(dotsFor(0), 0)
  assert.equal(dotsFor(1), 1)
  assert.ok(dotsFor(20) > dotsFor(2))
  assert.equal(dotsFor(5000), 6)
})

test('sources: campus first, the biggest places, everyone else folded together', () => {
  const data = {
    places: [place('a', 9), place('b', 8), place('campus', 2), place('c', 7), place('d', 6), place('e', 1, { students: 5, devices: { mobile: 4, tablet: 2 } })],
    other: { students: 2, parents: 1 }, unknown: 3, outside_ph: [{ country: 'US', count: 2 }],
  }
  const sources = sourcesFrom(data)
  assert.deepEqual(sources.map((s) => s.key), ['campus', 'a', 'b', 'c', 'other'])
  assert.equal(sources[0].label, 'Campus')
  assert.equal(sources[1].label, 'a')
  assert.equal(sources.at(-1).people, 6 + 6 + 3 + 3 + 2)
  assert.equal(sourcesFrom({ places: [place('e', 1, { students: 5, devices: { mobile: 4, tablet: 2 } })] })[0].mobile, 1)
  assert.deepEqual(sourcesFrom({ places: [] }), [])
})

test('every node and dot path stays inside the picture, wide and narrow', () => {
  for (const width of [320, 500, 759, 760, 878, 1100]) {
    for (const count of [0, 1, 3, 5]) {
      const { height, vertical, nodes, links } = layout(width, Array.from({ length: count }, (_, i) => `s${i}`))
      assert.equal(vertical, width < 760)
      for (const n of Object.values(nodes)) {
        assert.ok(n.x - n.w / 2 >= 0 && n.x + n.w / 2 <= width, `x at ${width}`)
        assert.ok(n.y - n.h / 2 >= 0 && n.y + n.h / 2 <= height, `y at ${width}`)
      }
      assert.equal(links.length, count + 5)
      assert.ok(links.every((l) => l.d.startsWith('M ') && !l.d.includes('NaN')))
      const boxes = Object.values(nodes)
      assert.ok(boxes.every((a, i) => boxes.slice(i + 1).every((b) => Math.abs(a.x - b.x) >= (a.w + b.w) / 2 || Math.abs(a.y - b.y) >= (a.h + b.h) / 2)), `overlap at ${width}`)
    }
  }
})
