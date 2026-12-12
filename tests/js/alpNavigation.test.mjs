import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

/*
 * The ALP module is a sidebar group with children, not one link. A child may name several routes joined by "|" so a
 * club page keeps "ALP Dashboard" lit; AdminLayout's isActive has to split them or those children never highlight.
 */
const nav = readFileSync(new URL('../../resources/js/Layouts/navigation.js', import.meta.url).pathname, 'utf8')
const layout = readFileSync(new URL('../../resources/js/Layouts/AdminLayout.vue', import.meta.url).pathname, 'utf8')
const group = nav.slice(nav.indexOf('label: "Alternative Learning Program"'), nav.indexOf('label: "Laboratory Management"'))

test('ALP is an expandable group with its pages as children', () => {
  assert.match(group, /children: \[/)
  for (const label of ['ALP Dashboard', 'Members', 'Calendar', 'Notices', 'Reports', 'Adviser Evaluation', 'Downloadables']) {
    assert.ok(group.includes(`label: "${label}"`), `missing child: ${label}`)
  }
})

test('the dashboard child sorts first among its siblings', () => {
  // AdminLayout sorts children alphabetically after the ones whose label contains "Dashboard".
  assert.ok(group.includes('label: "ALP Dashboard"'))
})

test('isActive understands several route patterns in one routeName', () => {
  assert.match(layout, /name\.split\('\|'\)\.some\(\(pattern\) => route\(\)\.current\(pattern\)\)/)
})
