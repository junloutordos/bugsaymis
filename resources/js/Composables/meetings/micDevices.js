// Pure helpers for choosing a microphone (unit-tested; no DOM access here).

// A chosen device is requested with `exact` so that a mic that has since been unplugged makes getUserMedia
// fail (OverconstrainedError) instead of silently recording from some other microphone.
export function audioConstraints(deviceId) {
  const base = { channelCount: 1, echoCancellation: true, noiseSuppression: true, autoGainControl: true }
  return { audio: deviceId ? { ...base, deviceId: { exact: deviceId } } : base }
}

// Audio inputs only; drop Chrome's "communications" alias and duplicates. Names are hidden by the browser
// until mic permission is granted, so fall back to numbered names.
export function listMicrophones(devices) {
  const seen = new Set()
  return devices
    .filter((d) => d.kind === 'audioinput' && d.deviceId && d.deviceId !== 'communications' && !seen.has(d.deviceId) && seen.add(d.deviceId))
    .map((d, i) => ({ id: d.deviceId, label: d.label || `Microphone ${i + 1}` }))
}

// True when there are inputs but none has a label yet — i.e. permission has not been granted.
export function needsPermissionForLabels(devices) {
  const inputs = devices.filter((d) => d.kind === 'audioinput')
  return inputs.length > 0 && inputs.every((d) => !d.label)
}

// True only when the page's Permissions-Policy forbids the microphone (a server header), as opposed to the
// user clicking "Block". In that case the address-bar permission has no effect.
export function micBlockedByPolicy(doc) {
  const policy = doc?.permissionsPolicy || doc?.featurePolicy
  return typeof policy?.allowsFeature === 'function' && policy.allowsFeature('microphone') === false
}

export const MIC_POLICY_MESSAGE = 'The server is blocking microphone access (Permissions-Policy), so the browser setting has no effect. Please contact the administrator.'
