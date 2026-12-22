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

const read = (path) => readFileSync(new URL(`../../resources/js/${path}`, import.meta.url), 'utf8')

test('the page stays mounted under the skeleton', () => {
  assert.match(layout, /<LoadingRegion/)
  assert.doesNotMatch(layout, /isNavigating/)
  assert.doesNotMatch(read('Components/LoadingRegion.vue'), /<slot[^>]*v-(if|else|show)/)
})

test('nothing from loading is printed', () => {
  assert.match(read('Components/LoadingRegion.vue'), /print:hidden/)
})

test('the skeleton has no fixed colours and no logo loader', () => {
  const skeleton = read('Components/PageSkeleton.vue')
  assert.doesNotMatch(skeleton, /#[0-9a-fA-F]{6}/)
  assert.doesNotMatch(skeleton, /AtlasMarkLoader/)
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

test('every shape has its own layout', () => {
  const skeleton = read('Components/PageSkeleton.vue')
  for (const s of ['dashboard', 'detail', 'form', 'cards', 'calendar', 'chat']) assert.match(skeleton, new RegExp(`type === '${s}'`), s)
})

test('tables use the shared skeleton', () => {
  const table = read('Components/AppTable.vue')
  assert.doesNotMatch(table, /animate-pulse/)
  assert.match(table, /SkeletonRows/)
  assert.match(read('Components/SkeletonRows.vue'), /aria-busy="true"/)
})

test('the Student Portal loads the same way', () => {
  assert.match(read('Layouts/StudentPortalLayout.vue'), /<LoadingRegion>\s*<slot \/>\s*<\/LoadingRegion>/)
})

test('panel and table placeholders are not printed', () => {
  assert.match(read('Components/SkeletonRows.vue'), /class="skeleton-group print:hidden"/)
  assert.match(read('Components/AppTable.vue'), /<tbody v-if="loading" class="[^"]*print:hidden/)
})
