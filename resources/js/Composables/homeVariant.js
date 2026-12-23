// The placeholder is drawn before the dashboard's data arrives, so it cannot know whether this
// person gets the faculty layout. The dashboard records what it showed; the next visit reads it.
const key = (userId) => `home-variant:${userId}`

// Reading localStorage itself can throw when the browser blocks storage.
export const rememberHomeVariant = (userId, isFaculty, storage) => {
  try {
    (storage ?? globalThis.localStorage).setItem(key(userId), isFaculty ? 'faculty' : 'staff')
  } catch { /* the placeholder falls back to the staff layout */ }
}

export const recalledHomeVariant = (userId, storage) => {
  try {
    return (storage ?? globalThis.localStorage).getItem(key(userId)) === 'faculty' ? 'faculty' : 'staff'
  } catch {
    return 'staff'
  }
}
