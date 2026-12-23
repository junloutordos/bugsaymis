import { escapeHtml } from './escapeHtml.js'

// SweetAlert2 reads titles, button labels and the short form's message as HTML, so a name or a
// server message in one of them could run script. None of those are meant to carry markup here,
// so they are made plain for every dialog at once. `html:` stays HTML: escape values put into it.

export function plainParams(params) {
  if (!params) return params
  const out = { ...params }
  if (typeof out.title === 'string' || typeof out.title === 'number') {
    out.titleText = String(out.title)
    delete out.title
  }
  const escaped = ['confirmButtonText', 'denyButtonText', 'cancelButtonText']
  // A text box sets these as plain properties; dropdowns and checkboxes parse them as HTML.
  if (out.input === 'select') escaped.push('inputPlaceholder')
  if (out.input === 'checkbox') escaped.push('inputPlaceholder', 'inputLabel')
  escaped.forEach((k) => { if (typeof out[k] === 'string') out[k] = escapeHtml(out[k]) })
  if (out.inputOptions?.constructor === Object) {
    out.inputOptions = Object.fromEntries(Object.entries(out.inputOptions).map(([k, v]) => [k, typeof v === 'string' ? escapeHtml(v) : v]))
  }
  return out
}

/** `Swal.fire(title, message, icon)` as parameters, or null when a parameter object was passed. */
export function plainArgs(args) {
  if (typeof args[0] === 'object' && args[0] !== null) return null
  const [title, text, icon] = args
  return Object.fromEntries(Object.entries({ title, text, icon }).filter(([, v]) => v !== undefined))
}

/** Patches the shared class, so dialogs made with `Swal.mixin` inherit it. */
export function installPlainDialogs(Swal) {
  const { argsToParams } = Swal
  const { _main, update } = Swal.prototype
  Swal.argsToParams = (args) => plainArgs(args) ?? argsToParams(args)
  Swal.prototype._main = function (params, mixinParams) {
    return _main.call(this, plainParams(params), plainParams(mixinParams) ?? {})
  }
  Swal.prototype.update = function (params) {
    return update.call(this, plainParams(params))
  }
}
