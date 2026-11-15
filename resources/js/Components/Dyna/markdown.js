import { marked } from 'marked'
import DOMPurify from 'dompurify'

marked.setOptions({ gfm: true, breaks: true })

DOMPurify.addHook('afterSanitizeAttributes', (node) => {
  if (node.tagName === 'A') node.setAttribute('rel', 'noopener noreferrer')
})

/** Markdown -> sanitised HTML. Tables get a scroll wrapper so wide ones never push the panel sideways. */
export function renderMarkdown(text) {
  const html = marked.parse(text || '', { async: false })
  const clean = DOMPurify.sanitize(html, { USE_PROFILES: { html: true }, FORBID_TAGS: ['style', 'form', 'input', 'button', 'img', 'picture', 'source', 'video', 'audio', 'iframe', 'object', 'embed'], FORBID_ATTR: ['style'] })
  return clean.replace(/<table/g, '<div class="dyna-table"><table').replace(/<\/table>/g, '</table></div>')
}
