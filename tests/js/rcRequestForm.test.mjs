import assert from 'node:assert/strict'
import { test } from 'node:test'
import { MAX_TOTAL, blockedMessage, callSentence, draftOf, fileBytes, neededFiles, stepForError, validateStep } from '../../resources/js/Pages/RequestCenter/Components/requestForm.js'

const blank = () => ({
  series: 'A', requester_kind: 'self', scholar_last: '', scholar_first: '', scholar_middle: '', scholar_ext: '',
  requester_last: '', requester_first: '', requester_middle: '', requester_ext: '', batch_year: '', email: '', contact: '',
  purpose: '', documents: [], pages: {}, attachments: [], consent: false, code: '', website: '',
})
const filled = () => ({ ...blank(), scholar_last: 'Santos', scholar_first: 'Maria', batch_year: '2019', email: 'maria@example.com', contact: '0917 000 0000', consent: true })
const uri = (bytes) => 'data:application/pdf;base64,' + Buffer.alloc(bytes).toString('base64')

test('step 1 asks for every required detail, and not for the optional names', () => {
  assert.deepEqual(Object.keys(validateStep(1, blank())).sort(), ['batch_year', 'consent', 'contact', 'email', 'scholar_first', 'scholar_last'])
  assert.deepEqual(validateStep(1, filled()), {})
})

test('a representative gives their own name too', () => {
  assert.deepEqual(Object.keys(validateStep(1, { ...filled(), requester_kind: 'representative' })).sort(), ['requester_first', 'requester_last'])
})

test('a half typed email and a worded contact number are refused', () => {
  const errors = validateStep(1, { ...filled(), email: 'maria@example', contact: 'call me' })
  assert.match(errors.email, /complete email/)
  assert.match(errors.contact, /call or text/)
})

test('step 2 needs a document, a purpose and the pages of a per page document', () => {
  const documents = [{ id: 5, fee_unit: 'per_page' }]
  assert.deepEqual(Object.keys(validateStep(2, blank(), { documents })).sort(), ['documents', 'purpose'])
  assert.deepEqual(Object.keys(validateStep(2, { ...blank(), documents: [5], purpose: 'Work', pages: { 5: 0 } }, { documents })), ['pages.5'])
})

test('step 3 names each missing file and refuses too much in all', () => {
  const needed = neededFiles([{ requirements: [{ key: 'valid_id', label: 'Valid ID', required: true }, { key: 'extra', label: 'Extra', required: false }] }], 'representative')
  assert.deepEqual(needed.map((n) => n.key), ['valid_id', 'extra', 'requester_id', 'authorization_letter'])
  assert.deepEqual(Object.keys(validateStep(3, blank(), { needed })), ['attachments.valid_id', 'attachments.requester_id', 'attachments.authorization_letter'])

  const big = { ...blank(), attachments: ['valid_id', 'requester_id', 'authorization_letter'].map((key) => ({ key, data_uri: uri(MAX_TOTAL / 2) })) }
  assert.match(validateStep(3, big, { needed }).attachments, /12 MB/)
})

test('a file is measured by its own size, not the size of its text', () => {
  assert.equal(fileBytes({ data_uri: uri(1000) }), 1000)
})

test('step 4 needs the six digits', () => {
  assert.ok(validateStep(4, { ...blank(), code: '123' }).code)
  assert.deepEqual(validateStep(4, { ...blank(), code: '123456' }), {})
})

test('a server error opens the step that owns it', () => {
  assert.deepEqual(['scholar_last', 'series', 'contact', 'documents', 'pages.3', 'attachments.0.name', 'code', 'website'].map(stepForError), [1, 1, 1, 2, 2, 3, 4, 4])
})

test('the saved draft keeps typed answers but no files, code or consent', () => {
  const draft = draftOf({ ...filled(), attachments: [{ key: 'valid_id', data_uri: 'x' }], code: '123456', website: 'w' })
  assert.equal(draft.scholar_last, 'Santos')
  assert.deepEqual(['attachments', 'code', 'website', 'consent'].filter((k) => k in draft), [])
})

test('the spoken call reads the number a digit at a time', () => {
  assert.equal(callSentence('R-012', 'Window 1'), 'Number R, 0 1 2. Please proceed to Window 1.')
})

test('a refusal from the server gate is put in plain words', () => {
  assert.match(blockedMessage(429), /Wait a minute/)
  assert.match(blockedMessage(413), /too large/)
  assert.equal(blockedMessage(500), null)
})
