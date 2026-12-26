(() => {
  const form = document.getElementById('ocn-step')
  if (!form) return
  // Only continue a just-confirmed POST. A reload pauses for explicit resumption.
  const timer = setTimeout(() => form.requestSubmit(), 1300)
  document.addEventListener('submit', () => clearTimeout(timer), { once: true })
  window.addEventListener('pagehide', () => clearTimeout(timer), { once: true })
})()
