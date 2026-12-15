// Rules of the public request form, apart from the screen so they can be tested.
// The server checks everything again (PublicController).
export const STEPS = ['About you', 'Documents', 'Requirements', 'Review and verify']
export const MAX_FILE = 5 * 1024 * 1024
export const MAX_TOTAL = 12 * 1024 * 1024

const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/
const CONTACT = /^\+?[0-9][0-9 ()-]{6,}$/
const blank = (v) => !String(v ?? '').trim()

export function fileBytes({ data_uri: uri = '' }) {
  const data = uri.slice(uri.indexOf(',') + 1)
  return Math.floor((data.length * 3) / 4) - (data.endsWith('==') ? 2 : data.endsWith('=') ? 1 : 0)
}

export const totalBytes = (attachments) => attachments.reduce((sum, a) => sum + fileBytes(a), 0)

/** The files asked for by the chosen documents, plus a representative's own. */
export function neededFiles(chosen, kind) {
  const list = [...new Map(chosen.flatMap((d) => d.requirements ?? []).map((r) => [r.key, r])).values()]
  if (kind !== 'self') {
    list.push({ key: 'requester_id', label: 'Your own valid ID', required: true }, { key: 'authorization_letter', label: 'Signed authorization letter', required: true })
  }
  return list
}

export function validateStep(step, form, { documents = [], needed = [] } = {}) {
  const errors = {}
  if (step === 1) {
    if (blank(form.scholar_last)) errors.scholar_last = 'Enter the last name.'
    if (blank(form.scholar_first)) errors.scholar_first = 'Enter the first name.'
    if (form.requester_kind !== 'self') {
      if (blank(form.requester_last)) errors.requester_last = 'Enter your last name.'
      if (blank(form.requester_first)) errors.requester_first = 'Enter your first name.'
    }
    const year = Number(form.batch_year)
    if (blank(form.batch_year)) errors.batch_year = 'Enter the year graduated or last attended.'
    else if (!Number.isInteger(year) || year < 1990 || year > 2100) errors.batch_year = 'Enter a year between 1990 and 2100.'
    if (blank(form.email)) errors.email = 'Enter your email address.'
    else if (!EMAIL.test(form.email.trim())) errors.email = 'Enter a complete email address, like name@example.com.'
    if (blank(form.contact)) errors.contact = 'Enter a contact number.'
    else if (!CONTACT.test(form.contact.trim())) errors.contact = 'Enter a number we can call or text.'
    if (!form.consent) errors.consent = 'Agree to the privacy notice to continue.'
  }
  if (step === 2) {
    if (!form.documents.length) errors.documents = 'Choose at least one document.'
    for (const d of documents) {
      if (d.fee_unit !== 'per_page' || !form.documents.includes(d.id)) continue
      const pages = Number(form.pages[d.id] ?? 1)
      if (!Number.isInteger(pages) || pages < 1 || pages > 200) errors[`pages.${d.id}`] = 'Enter a number of pages from 1 to 200.'
    }
    if (blank(form.purpose)) errors.purpose = 'Say what the documents are for.'
  }
  if (step === 3) {
    const attached = new Set(form.attachments.map((a) => a.key))
    for (const n of needed) if (n.required !== false && !attached.has(n.key)) errors[`attachments.${n.key}`] = `Attach: ${n.label}.`
    if (totalBytes(form.attachments) > MAX_TOTAL) errors.attachments = 'All files together must be 12 MB or smaller.'
  }
  if (step === 4 && !/^\d{6}$/.test(form.code)) errors.code = 'Enter the 6-digit code from your email.'
  return errors
}

export function stepForError(key) {
  if (/^(documents|pages|purpose)/.test(key)) return 2
  if (key.startsWith('attachments')) return 3
  return /^(code|website)/.test(key) ? 4 : 1
}

/** What may be kept in the browser while the form is open. */
export function draftOf(form) {
  const { attachments, code, website, consent, ...typed } = form
  return typed
}

export const callSentence = (code, window) => {
  const [letter, number] = String(code).split('-')
  return `Number ${letter}, ${[...(number ?? '')].join(' ')}. Please proceed to ${window}.`
}

/** Refusals that never reach the form's own validation. Null leaves them to the app. */
export const blockedMessage = (status) => ({
  429: 'Too many tries in a short time. Wait a minute, then try again. Nothing you typed is lost.',
  413: 'The files are too large to send together. Attach smaller copies and try again.',
}[status] ?? null)
