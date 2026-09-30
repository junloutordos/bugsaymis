// Unsent audio chunks survive a page reload / crash in IndexedDB. Private windows can block IndexedDB;
// in that case fall back to memory so recording still works (just without crash-recovery).
const DB_NAME = 'crc-meeting-chunks'
const STORE = 'chunks'
const memory = new Map()
let idbBroken = false

function open() {
  return new Promise((resolve, reject) => {
    const req = indexedDB.open(DB_NAME, 1)
    req.onupgradeneeded = () => req.result.createObjectStore(STORE, { keyPath: 'key' })
    req.onsuccess = () => resolve(req.result)
    req.onerror = () => reject(req.error)
  })
}

function tx(mode, fn) {
  return open().then(
    (db) =>
      new Promise((resolve, reject) => {
        const t = db.transaction(STORE, mode)
        const request = fn(t.objectStore(STORE))
        t.oncomplete = () => resolve(request.result)
        t.onerror = () => reject(t.error)
      }),
  )
}

async function guarded(idbFn, memFn) {
  if (!idbBroken) {
    try {
      return await idbFn()
    } catch (e) {
      idbBroken = true
    }
  }
  return memFn()
}

export const chunkStore = {
  put: (item) => {
    const { persisted, ...plain } = item // a Promise is not structured-cloneable
    return guarded(() => tx('readwrite', (s) => s.put(plain)), () => { memory.set(plain.key, plain) })
  },
  remove: (key) => guarded(() => tx('readwrite', (s) => s.delete(key)), () => { memory.delete(key) }),
  list: () => guarded(() => tx('readonly', (s) => s.getAll()), () => [...memory.values()]),
}
