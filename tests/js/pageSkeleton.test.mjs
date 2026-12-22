import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import { isPageChange, navigationKind, shapeFor, titleFor } from '../../resources/js/Composables/pageSkeleton.js'

const layout = readFileSync(new URL('../../resources/js/Layouts/AdminLayout.vue', import.meta.url), 'utf8')

test('moving to another page shows the skeleton', () => {
  assert.equal(isPageChange({ method: 'get', async: false }), true)
})

test('a timed background reload keeps the page on screen', () => {
  assert.equal(isPageChange({ method: 'get', async: true }), false)
})

test('a save keeps the page on screen', () => {
  assert.equal(isPageChange({ method: 'post', async: false }), false)
})

test('the layout shows the skeleton only for a page change', () => {
  assert.match(layout, /if \(isPageChange\(event\.detail\.visit\)\) \{/)
})

test('a background reload finishing does not end a page change', () => {
  assert.match(layout, /if \(event\.detail\.visit\.async\) return;/)
})

const get = (path, extra = {}) => ({ method: 'get', async: false, url: new URL(path, 'http://x.test'), ...extra })

test('a different path is a page load, the same path is a refresh', () => {
  assert.equal(navigationKind(get('/users'), '/dashboard'), 'page')
  assert.equal(navigationKind(get('/document-tracking?search=a'), '/document-tracking'), 'refresh')
  assert.equal(navigationKind(get('/users/'), '/users'), 'refresh')
  assert.equal(navigationKind(get('/users', { async: true }), '/dashboard'), null)
  assert.equal(navigationKind(get('/users', { method: 'post' }), '/dashboard'), null)
})

test('the shape follows the address', () => {
  const cases = {
    '/dashboard': 'dashboard', '/library/dashboard': 'dashboard', '/atlas-sentinel/health-dashboard': 'dashboard',
    '/users/create': 'form', '/users/5/edit': 'form', '/profile': 'form',
    '/calendar': 'calendar', '/class-records/4/section-calendar': 'calendar', '/chat': 'chat',
    '/users/5': 'detail', '/cycles/9f1c2b7a-1d2e-4c3b-9a8f-0123456789ab': 'detail',
    '/student-portal/learn': 'cards', '/users': 'list', '/': 'dashboard',
  }
  for (const [path, shape] of Object.entries(cases)) assert.equal(shapeFor(path), shape, path)
})

test('the title comes from the sidebar menu, including child items', () => {
  const menu = [{ type: 'section', label: 'Admin' }, { label: 'HR', children: [{ label: 'Employees', href: 'http://x.test/users' }] }]
  assert.equal(titleFor('/users', menu), 'Employees')
  assert.equal(titleFor('/nowhere', menu), null)
})
