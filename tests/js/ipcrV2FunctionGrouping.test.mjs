import test from 'node:test'
import assert from 'node:assert/strict'
import { groupConsecutiveByFunction } from '../../resources/js/Composables/ipcrV2FunctionGrouping.js'

const it = (id, fn) => ({ id, employee_function_id: fn })
const shape = (rows) => rows.map((r) => `${r.item.id}${r.isFirst ? `*${r.groupSize}` : ''}`)

test('adjacent items of one function share a single merged label cell', () => {
  const rows = groupConsecutiveByFunction([it(1, 10), it(2, 10), it(3, 11)])
  assert.deepEqual(shape(rows), ['1*2', '2', '3*1'])
})

test('items added later (higher ids, not adjacent) are pulled under their function', () => {
  const rows = groupConsecutiveByFunction([it(65, 76), it(66, 77), it(67, 77), it(68, 78), it(193, 76), it(194, 76), it(195, 76)])
  assert.deepEqual(shape(rows), ['65*4', '193', '194', '195', '66*2', '67', '68*1'])
})

test('items without a function keep their own position and are never merged', () => {
  const rows = groupConsecutiveByFunction([it(1, null), it(2, 5), it(3, null), it(4, 5)])
  assert.deepEqual(shape(rows), ['1*1', '2*2', '4', '3*1'])
})

test('empty list gives no rows', () => {
  assert.deepEqual(groupConsecutiveByFunction([]), [])
})
