/**
 * v-stack-table — phone card mode for plain <table>s (same behaviour as AppTable's auto stack).
 * Below 640px each row becomes a card (CSS in app.css `.table-stack`); desktop is untouched.
 * Eligible: exactly one header row, no spanning header cells, 2–12 columns.
 */
export const labelTable = (table) => {
  const heads = table.querySelectorAll('thead tr')
  const ths = heads.length === 1 ? [...heads[0].children] : []
  const ok = ths.length >= 2 && ths.length <= 12 && ths.every((th) => !th.colSpan || th.colSpan === 1)
  table.classList.toggle('table-stack', ok)
  if (!ok) return
  const labels = ths.map((th) => (th.getAttribute('data-label') ?? th.textContent ?? '').replace(/\s+/g, ' ').trim())
  // The card title is the first column with a real header (skips checkbox / # / No. lead columns)
  const titleIdx = labels.findIndex((l) => l && !/^(#|no\.?|select|actions?)$/i.test(l))
  table.querySelectorAll('tbody tr').forEach((tr) => {
    ;[...tr.children].forEach((td, i) => {
      if (td.colSpan > 1) { td.dataset.span = '1'; return }
      const l = labels[i] ?? ''
      if (td.getAttribute('data-label') !== l) td.setAttribute('data-label', l)
      if (i === titleIdx) { if (td.getAttribute('data-title') !== '1') td.setAttribute('data-title', '1') }
      else if (td.hasAttribute('data-title')) td.removeAttribute('data-title')
    })
  })
}

const observers = new WeakMap()

export const vStackTable = {
  mounted(el) {
    labelTable(el)
    const mo = new MutationObserver(() => labelTable(el))
    mo.observe(el, { childList: true, subtree: true })
    observers.set(el, mo)
  },
  unmounted(el) {
    observers.get(el)?.disconnect()
    observers.delete(el)
  },
}
