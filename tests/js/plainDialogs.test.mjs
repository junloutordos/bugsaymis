import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { plainArgs, plainParams } from '../../resources/js/Utils/plainDialogs.js'

const evil = '<img src=x onerror=alert(1)>'
const safe = '&lt;img src=x onerror=alert(1)&gt;'

test('a dialog title is shown as text', () => {
  assert.deepEqual(plainParams({ title: evil, icon: 'warning' }), { titleText: evil, icon: 'warning' })
})

test('the short form shows its message as text', () => {
  assert.deepEqual(plainArgs(['Error', evil, 'error']), { title: 'Error', text: evil, icon: 'error' })
  assert.equal(plainArgs([{ title: 'x' }]), null)
})

test('button labels and dropdown options are escaped', () => {
  const out = plainParams({ confirmButtonText: evil, input: 'select', inputPlaceholder: evil, inputOptions: { 7: evil } })
  assert.equal(out.confirmButtonText, safe)
  assert.equal(out.inputPlaceholder, safe)
  assert.equal(out.inputOptions[7], safe)
})

test('a text box placeholder is left alone, because it is already plain', () => {
  assert.equal(plainParams({ input: 'text', inputPlaceholder: "Reason (don't skip)" }).inputPlaceholder, "Reason (don't skip)")
})

test('html written on purpose is left alone, and the fix is installed at startup', () => {
  assert.equal(plainParams({ html: '<b>ok</b>' }).html, '<b>ok</b>')
  assert.match(readFileSync(new URL('../../resources/js/app.js', import.meta.url), 'utf8'), /installPlainDialogs\(Swal\)/)
})

// Every `html:` below mixes markup with values people typed, so each value is escaped.
test('dialogs that build their own html escape what goes into it', () => {
  const read = (p) => readFileSync(new URL(`../../resources/js/${p}`, import.meta.url), 'utf8')
  for (const [file, raw] of [
    ['Components/Access/DelegationsTab.vue', /<b>\$\{d\.delegat(e|or)\.name\}/],
    ['Pages/ClassRecord/Show.vue', /data\.warnings\.join\('<br>'\)|text-xs">\$\{l\}/],
    ['Pages/ClassRecord/components/IlaGrid.vue', />\$\{c\.name\}<|value="\$\{dateObj\.title/],
    ['Pages/FacultyLoading/AutoSchedule/Index.vue', /• \$\{c\}|<p>\$\{message\}/],
    ['Pages/HR/Leave/Credits/ServiceCredits.vue', /<b>\$\{record\.user\?\.name\}/],
    ['Pages/ITJobRequests/ICTEquipments.vue', /<strong>\$\{(sw\.name|eq\.agent_device\.hostname)\}/],
    ['Pages/Guidance/Consultations/Index.vue', /<strong>\$\{data\.report\?\.cs_no/],
    ['Pages/PDS/Form.vue', /Object\.values\(errors\)\.join\('<br>'\)/],
  ]) assert.doesNotMatch(read(file), raw, file)
})
