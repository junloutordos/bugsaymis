// Only a move to another page blanks the content. Background reloads (polling) must not.
export const isPageChange = (visit) => visit.method === 'get' && !visit.async
