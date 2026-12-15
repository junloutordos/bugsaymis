import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

const nav = readFileSync(new URL('../../resources/js/Layouts/navigation.js', import.meta.url).pathname, 'utf8')
const section = (label) => nav.search(new RegExp(`type: "section",\\s*label: "${label}"`))

test('the Request Center sits under Student Services', () => {
  const at = nav.indexOf('label: "Request Center"')
  assert.ok(section('Student Services') > -1 && at > section('Student Services'), 'it is above the Student Services heading')
  assert.ok(at < section('Reports'), 'it is past the end of Student Services')
  assert.equal(nav.indexOf('label: "Request Center"', at + 1), -1, 'listed twice')
})
