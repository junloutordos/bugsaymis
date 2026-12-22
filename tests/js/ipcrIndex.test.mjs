import test from 'node:test'
import assert from 'node:assert/strict'
import { pickPeriodId, progressCounts, canDelete, lastUpdate } from '../../resources/js/Utils/ipcrIndex.js'

test('the current period is picked, even when it is not the newest open one', () => {
  assert.equal(pickPeriodId([{ id: 9, is_current: false }, { id: 8, is_current: true }]), 8)
})

test('with none marked current the first open period is picked, and none open gives null', () => {
  assert.equal(pickPeriodId([{ id: 9, is_current: false }, { id: 8 }]), 9)
  assert.equal(pickPeriodId([]), null)
})

test('progress counts core and support rows, ignoring blank text', () => {
  const record = {
    core_items: [{ target: 'a', actual_accomplishment: '  ' }, { target: '', actual_accomplishment: 'done' }],
    support_items: [{ target: 'b', actual_accomplishment: null }],
  }
  assert.deepEqual(progressCounts(record), { total: 3, targets: 2, accomplishments: 1 })
})

test('a record with no rows counts zero', () => {
  assert.deepEqual(progressCounts({}), { total: 0, targets: 0, accomplishments: 0 })
})

test('only new or returned records of a period that is not closed can be deleted', () => {
  const open = { status: 'open' }
  assert.equal(canDelete({ status: 'New Target', period: open }), true)
  assert.equal(canDelete({ status: 'Returned for Revision', period: open }), true)
  assert.equal(canDelete({ status: 'For Review', period: open }), false)
  assert.equal(canDelete({ status: 'New Target', period: { status: 'closed' } }), false)
})

test('last update is the newest status log, else the record timestamp', () => {
  assert.equal(
    lastUpdate({ updated_at: '2026-01-01T00:00:00Z', status_logs: [{ created_at: '2026-03-01T00:00:00Z' }, { created_at: '2026-02-01T00:00:00Z' }] }),
    '2026-03-01T00:00:00Z',
  )
  assert.equal(lastUpdate({ updated_at: '2026-01-01T00:00:00Z', status_logs: [] }), '2026-01-01T00:00:00Z')
  assert.equal(lastUpdate({}), null)
})

// ── The page and its card ────────────────────────────────────────────────
const { readFileSync } = await import('node:fs')
const { parse, compileScript, compileTemplate } = await import('@vue/compiler-sfc')

function compile(rel) {
  const source = readFileSync(new URL(`../../resources/js/${rel}`, import.meta.url), 'utf8')
  const { descriptor, errors } = parse(source, { filename: rel })
  assert.deepEqual(errors.map(String), [], `${rel} parse`)
  const script = compileScript(descriptor, { id: rel, inlineTemplate: false })
  const tpl = compileTemplate({ source: descriptor.template.content, filename: rel, id: rel, compilerOptions: { bindingMetadata: script.bindings } })
  assert.deepEqual(tpl.errors.map(String), [], `${rel} template`)
  return source
}

test('the card compiles, reuses the journey logic and has its four states', () => {
  const src = compile('Components/IPCRV2/IpcrV2CurrentPeriodCard.vue')
  assert.match(src, /journeyFor\(/)
  assert.match(src, /No rows yet/)
  assert.match(src, /No rating period is open/)
  assert.match(src, /readiness\.blocker/)
  assert.match(src, /hr_deadline/)
  assert.match(src, /journey\.returned/)
})

test('the page mounts the card and matches the picked period as a number', () => {
  const src = compile('Pages/IPCRV2/EmployeeIpcrV2Index.vue')
  assert.match(src, /<IpcrV2CurrentPeriodCard/)
  assert.match(src, /pickPeriodId\(/)
  assert.match(src, /Number\(selectedPeriodId\.value\)/)
})

test('accomplishment progress waits until the targets are approved', () => {
  const src = readFileSync(new URL('../../resources/js/Components/IPCRV2/IpcrV2CurrentPeriodCard.vue', import.meta.url), 'utf8')
  assert.match(src, /journey\.value\?\.stageIndex >= 2/)
})

test('the history table shows adjective and last update, shares status colours and guards delete', () => {
  const src = compile('Pages/IPCRV2/EmployeeIpcrV2Index.vue')
  assert.match(src, /title="My IPCR"/)
  assert.match(src, /ipcrStatusClass\(record\.status\)/)
  assert.doesNotMatch(src, /statusBadgeColor/)
  assert.match(src, /final_adjectival_rating/)
  assert.match(src, /lastUpdate\(record\)/)
  assert.match(src, /canDelete\(record\)/)
  assert.match(src, /confirmDelete\(/)
  assert.match(src, /records\.length > 10/)
  assert.match(src, /watch\(searchQuery/)
  assert.doesNotMatch(src, /truncate" :title="record\.remarks"/)
})
