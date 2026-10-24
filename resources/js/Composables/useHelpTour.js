// Spotlight tours. driver.js (and its CSS) load only when a tour is started.
// A step's `target` is a data-help="…" anchor on the page; steps whose anchor is not on
// screen (collapsed section, missing permission) are skipped, and a step with no target
// is a centered card, used for the introduction.
/** True when at least one of the tour's anchors is on screen right now. */
export function tourReady(tour) {
  return tour.steps.some(s => s.target && document.querySelector(`[data-help="${s.target}"]`))
}

export async function startTour(tour) {
  const [{ driver }] = await Promise.all([
    import('driver.js'),
    import('driver.js/dist/driver.css'),
  ])

  const steps = tour.steps
    .filter(s => !s.target || document.querySelector(`[data-help="${s.target}"]`))
    .map(s => ({
      ...(s.target ? { element: `[data-help="${s.target}"]` } : {}),
      popover: {
        title: s.title,
        description: s.body,
        side: s.side || 'bottom',
        align: 'start',
      },
    }))

  if (steps.filter(s => s.element).length === 0) return false

  const d = driver({
    steps,
    popoverClass: 'atlas-tour',
    showProgress: true,
    progressText: 'Step {{current}} of {{total}}',
    nextBtnText: 'Next',
    prevBtnText: 'Back',
    doneBtnText: 'Done',
    overlayOpacity: 0.55,
    stagePadding: 6,
    stageRadius: 10,
    smoothScroll: true,
    allowKeyboardControl: true,
  })
  d.drive()
  return true
}
