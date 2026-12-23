import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

const page = readFileSync(new URL('../../resources/js/Pages/SoftwareRequests/Manage/Queue.vue', import.meta.url), 'utf8')

// SweetAlert2 renders `title` as HTML and `text` as plain text.
test('the delete dialog keeps what the requester typed out of its HTML title', () => {
  const call = page.match(/confirmDelete\(([\s\S]*?)\n  \)/)[1]
  assert.match(call, /\{ title: 'Delete this request\?' \}/)
})
