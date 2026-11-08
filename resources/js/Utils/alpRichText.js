// Helpers shared by the ALP formatted-text editor and its character counters.
// Mirrors App\Services\ALP\AlpRichText: values saved before the rich editor are
// plain text and are treated as one paragraph per line.

const looksLikeHtml = (value) => /<\s*\/?\s*[a-z][a-z0-9]*[^>]*>/i.test(value)

const escapeHtml = (value) => value.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')

export const toEditorHtml = (value) => {
  const text = String(value ?? '')
  if (text.trim() === '') return ''
  if (looksLikeHtml(text)) return text
  return text
    .split(/\r?\n/)
    .filter((line) => line.trim() !== '')
    .map((line) => `<p>${escapeHtml(line.trim())}</p>`)
    .join('')
}

// Visible text used for the character cap: paragraphs and list items are separated by one newline.
export const plainText = (value) => {
  const html = toEditorHtml(value)
  if (html === '') return ''
  const doc = new DOMParser().parseFromString(`<body>${html}</body>`, 'text/html')
  doc.body.querySelectorAll('br').forEach((br) => br.replaceWith('\n'))
  const blocks = [...doc.body.querySelectorAll('p, li')]
  const text = blocks.length ? blocks.map((el) => el.textContent).join('\n') : doc.body.textContent
  return text.trim()
}

export const plainLength = (value) => [...plainText(value)].length
