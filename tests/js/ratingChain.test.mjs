import test from 'node:test'
import assert from 'node:assert/strict'
import { buildTree, healthItems } from '../../resources/js/Utils/ratingChain.js'

const node = (key, parent_key, title = key) => ({ key, parent_key, title, holders: [], rates: [], vacant: false })
const clean = { vacant: [], two_holders: [], no_rule: [], loops: [], self_escalations: [], no_rater: [], unmapped_plans: 0 }

test('nodes nest under the campus director in a stable order', () => {
  const root = buildTree([node('b', 'chief', 'Beta'), node('campus_director', null), node('chief', 'campus_director'), node('a', 'chief', 'Alpha')])
  assert.equal(root.key, 'campus_director')
  assert.deepEqual(root.children[0].children.map((c) => c.title), ['Alpha', 'Beta'])
})

test('a node whose parent is missing is kept under the root, and no nodes gives nothing', () => {
  const root = buildTree([node('campus_director', null), node('orphan', 'gone')])
  assert.deepEqual(root.children.map((c) => c.key), ['orphan'])
  assert.equal(buildTree([]), null)
})

test('health shows OK lines when nothing is wrong', () => {
  const items = healthItems(clean)
  assert.ok(items.length >= 3)
  assert.ok(items.every((i) => i.level === 'ok'))
})

test('health counts and lists what is wrong', () => {
  const items = healthItems({ ...clean, vacant: ['SCALE Coordinator'], unmapped_plans: 3 })
  const warnings = items.filter((i) => i.level === 'warn')
  assert.deepEqual(warnings.map((i) => i.text), ['1 position without a holder', '3 work plans still use the old "Rated By" text'])
  assert.deepEqual(warnings[0].details, ['SCALE Coordinator'])
})

test('no health data gives no lines', () => {
  assert.deepEqual(healthItems(null), [])
})
