import { DASHBOARD_LAYOUTS } from './dashboardLayouts.js'

// Only a move to another page blanks the content. Background reloads (polling) must not.
export const isPageChange = (visit) => visit.method === 'get' && !visit.async

const trimmed = (path) => path.replace(/\/+$/, '') || '/'

// Same path means the person is filtering, sorting or paging where they already are.
export const navigationKind = (visit, currentPath) => {
  if (!isPageChange(visit)) return null
  return trimmed(visit.url.pathname) === trimmed(currentPath) ? 'refresh' : 'page'
}

// Addresses the rules below would get wrong.
const SHAPE_OVERRIDES = {
  '/': 'home',
  '/dashboard': 'home',
  '/profile': 'form',
  '/student-portal/profile': 'form',
  '/student-portal/learn': 'cards',
}

const RECORD_ID = /^(\d+|[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})$/i

export const shapeFor = (pathname) => {
  const path = trimmed(pathname)
  if (SHAPE_OVERRIDES[path]) return SHAPE_OVERRIDES[path]
  if (DASHBOARD_LAYOUTS[path]) return 'module'
  const parts = path.split('/').filter(Boolean)
  const last = parts[parts.length - 1] ?? ''
  if (last === 'dashboard' || last.endsWith('-dashboard')) return 'dashboard'
  if (last === 'create' || last === 'edit') return 'form'
  if (last === 'calendar' || last.endsWith('-calendar')) return 'calendar'
  if (parts[0] === 'chat') return 'chat'
  return RECORD_ID.test(last) ? 'detail' : 'list'
}

export const titleFor = (pathname, menuItems) => {
  const path = trimmed(pathname)
  for (const item of menuItems) {
    if (item.children) {
      const found = titleFor(path, item.children)
      if (found) return found
    } else if (item.href && trimmed(new URL(item.href, 'http://x').pathname) === path) {
      return item.label
    }
  }
  return null
}
