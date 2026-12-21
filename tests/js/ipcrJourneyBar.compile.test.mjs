import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { parse, compileScript, compileTemplate } from '@vue/compiler-sfc'

const ROOT = new URL('../../resources/js/', import.meta.url)
const read = (rel) => readFileSync(new URL(rel, ROOT), 'utf8')

/** Parses, compiles the script and the template of one .vue file; returns the source for string assertions. */
function compile(rel) {
  const source = read(rel)
  const { descriptor, errors } = parse(source, { filename: rel })
  assert.deepEqual(errors.map(String), [], `${rel} parse`)
  const script = compileScript(descriptor, { id: rel, inlineTemplate: false })
  assert.ok(script.content.length > 0, `${rel} script`)
  const tpl = compileTemplate({ source: descriptor.template.content, filename: rel, id: rel, compilerOptions: { bindingMetadata: script.bindings } })
  assert.deepEqual(tpl.errors.map(String), [], `${rel} template`)
  return source
}

test('the journey bar compiles and has an accessible stepper, six stages, and an action emit', () => {
  const src = compile('Components/IPCRV2/IpcrV2JourneyBar.vue')
  assert.match(src, /aria-label="IPCR progress"/)
  assert.match(src, /v-for="[^"]*journey\.stages"/)
  assert.match(src, /emit\('action'/)
  assert.match(src, /aria-expanded/)
})

test('the bar watches a sentinel to pin a slim one-line bar, and remembers the guide and collapse choices', () => {
  const src = read('Components/IPCRV2/IpcrV2JourneyBar.vue')
  assert.match(src, /ref="sentinel"/)
  assert.match(src, /v-show="pinned"/)
  assert.match(src, /new IntersectionObserver/)
  assert.match(src, /disconnect\(\)/)
  assert.match(src, /ipcr-journey-guide-open/)
  assert.match(src, /ipcr-journey-collapsed/)
  assert.match(src, /role="status"/)
})

const PAGES = {
  'Pages/IPCRV2/EmployeeIpcrV2Show.vue': 'employee',
  'Pages/IPCRV2/MyUnitIpcrV2Show.vue': 'myunit',
  'Pages/IPCRV2/DivisionChiefIpcrV2Show.vue': 'division_chief',
  'Pages/IPCRV2/HRIpcrV2Show.vue': 'hr',
  'Pages/IPCRV2/PMTIpcrV2Show.vue': 'pmt',
  'Pages/IPCRV2/AdminIpcrV2Show.vue': 'admin',
}

for (const [rel, viewer] of Object.entries(PAGES)) {
  test(`${rel} compiles and mounts the journey bar for the ${viewer} viewer`, () => {
    const src = compile(rel)
    assert.match(src, /<IpcrV2JourneyBar/)
    assert.ok(src.includes(`viewer="${viewer}"`), 'viewer attribute')
    assert.match(src, /:status="ipcr\.status"/)
    assert.match(src, /:status-logs="ipcr\.status_logs/)
  })
}

test('the Division Chief page can reopen a PMT-returned IPCR from both the bottom bar and the journey bar', () => {
  const src = compile('Pages/IPCRV2/DivisionChiefIpcrV2Show.vue')
  assert.match(src, /division-chief-ipcr-v2\.reopenAfterPmtReturn/)
  assert.match(src, /key === "reopenForRevision"/)
  assert.match(src, /v-if="ipcr\.status === 'PMT Returned for Revision'"[^>]*@click="reopenForRevision"/)
})

test('the function-request panel and form compile; both item tables offer Request removal; the employee page mounts both', () => {
  const panel = compile('Components/IPCRV2/IpcrV2FunctionRequestPanel.vue')
  assert.match(panel, /Your function requests/)
  assert.match(panel, /How function requests work/)
  assert.match(panel, /aria-expanded/)
  assert.match(panel, /function-requests\.withdraw/)

  const form = compile('Components/IPCRV2/IpcrV2FunctionRequestForm.vue')
  assert.match(form, /function-request-plans/)
  assert.match(form, /function-requests\.store/)
  assert.match(form, /What happens next/)

  for (const t of ['Core', 'Support']) {
    const table = compile(`Components/IPCRV2/IpcrV2${t}ItemsTable.vue`)
    assert.match(table, /request-removal/)
    assert.match(table, /<IpcrV2FunctionRowAction/)
  }
  const rowAction = compile('Components/IPCRV2/IpcrV2FunctionRowAction.vue')
  assert.match(rowAction, /Request removal/)
  assert.match(rowAction, /Removal requested/)
  assert.match(rowAction, /click\.stop/)

  const page = compile('Pages/IPCRV2/EmployeeIpcrV2Show.vue')
  assert.match(page, /<IpcrV2FunctionRequestPanel/)
  assert.match(page, /<IpcrV2FunctionRequestForm/)
  assert.match(page, /request-meta/)
})

test('the approver sees the weight effect in the drawer and decides a function request through its own modal (no signing PIN)', () => {
  const effect = compile('Components/IPCRV2/FunctionRequestWeightEffect.vue')
  assert.match(effect, /Effect on weights/)
  assert.match(effect, /keeps_accomplishments/)

  const modal = compile('Components/IPCRV2/FunctionRequestChangePlanModal.vue')
  assert.match(modal, /function-requests\.decision-plans/)
  assert.match(modal, /emit\(["']confirm["']/)
  assert.match(modal, /Change plan/)

  const drawer = read('Pages/Approvals/InboxDrawer.vue')
  assert.match(drawer, /FunctionRequestWeightEffect/)
  assert.match(drawer, /item\.extra\?\.preview/)

  const inbox = compile('Pages/Approvals/Inbox.vue')
  assert.match(inbox, /employee_function_requests/)
  assert.match(inbox, /<FunctionRequestChangePlanModal/)
  assert.match(inbox, /plan_ids/)
  assert.match(inbox, /errors\?\.request/)
})

test('the Division Chief page shows waiting function requests as a decision card the rater can approve, change or decline', () => {
  const card = compile('Components/IPCRV2/FunctionRequestDecisionCard.vue')
  assert.match(card, /Function requests waiting/)
  assert.match(card, /<FunctionRequestChangePlanModal/)
  assert.match(card, /approvals\.approve/)
  assert.match(card, /approvals\.decline/)
  assert.match(card, /Decline/)
  assert.match(card, /plan_ids/)

  const page = compile('Pages/IPCRV2/DivisionChiefIpcrV2Show.vue')
  assert.match(page, /<FunctionRequestDecisionCard/)
  assert.match(page, /functionRequests/)
})

test('the New/Removed pill matches the journey bar pill size and weight', () => {
  const effect = read('Components/IPCRV2/FunctionRequestWeightEffect.vue')
  assert.doesNotMatch(effect, /text-\[10px\]/)
  assert.match(effect, /text-\[11px\] font-semibold/)
  const panel = read('Components/IPCRV2/IpcrV2FunctionRequestPanel.vue')
  assert.doesNotMatch(panel, /text-\[10px\] font-bold/)
})
