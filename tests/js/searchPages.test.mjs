import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

const read = (page) => readFileSync(new URL(`../../resources/js/Pages/${page}.vue`, import.meta.url), 'utf8')

// Search, filter and sort handlers: reloading the same list must not rebuild the page
const HANDLERS = {
  'Health/Schedule/Index': ['search'],
  'Health/Consultations/Index': ['doSearch'],
  'Library/Attendance': ['search'],
  'Library/Collections/Index': ['applyFilters', 'clearFilters', 'sortBy'],
  'Library/Categories/Index': ['search'],
  'Library/Borrowings/Index': ['doSearch'],
  'HumanResource/Schedule/Index': ['search'],
}

for (const [page, names] of Object.entries(HANDLERS)) {
  test(`${page} keeps its search box while the list reloads`, () => {
    for (const name of names) {
      const body = read(page).match(new RegExp(`(?:function ${name}\\b|const ${name} =)[\\s\\S]*?router\\.get\\([^\\n]*`))
      assert.ok(body, `${name} not found`)
      assert.match(body[0], /preserveState: true/, name)
    }
  })
}

// Keeping state means a value copied from the props once would never show the new results
test('result lists stay live after a reload', () => {
  for (const [page, list] of [['Health/Schedule/Index', 'schedules'], ['HumanResource/Schedule/Index', 'schedules'], ['Library/Borrowings/Index', 'borrowings']]) {
    assert.match(read(page), new RegExp(`const ${list} = computed\\(`), page)
  }
})
