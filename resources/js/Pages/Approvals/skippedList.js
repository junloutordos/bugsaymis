// The "skipped" list of a bulk approval. Reasons are server/exception text, so build DOM nodes with
// textContent instead of interpolating into SweetAlert's `html` string.
export function skippedListNode(skipped) {
  const ul = document.createElement('ul')
  ul.style.cssText = 'text-align:left;font-size:13px'
  for (const s of skipped) {
    const li = document.createElement('li')
    li.textContent = `#${s.id}: ${s.reason}`
    ul.appendChild(li)
  }
  return ul
}
