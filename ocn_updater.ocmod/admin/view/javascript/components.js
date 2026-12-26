(() => {
  const plan = document.getElementById('ocn-plan')
  if (plan && plan.elements) {
    const update = () => {
      plan.querySelector('button').disabled = !document.querySelector('input[form="ocn-plan"]:checked')
    }
    document.addEventListener('change', update)
    update()
  }
  const form = document.getElementById('ocn-component-refresh')
  if (!form || !window.fetch) return
  const section = document.getElementById('ocn-components')
  const progress = form.querySelector('[role=status]')
  const buttons = [...section.querySelectorAll('button[type=submit]:not(:disabled)')]

  form.addEventListener('submit', async event => {
    event.preventDefault()
    if (form.hasAttribute('aria-busy')) return
    form.setAttribute('aria-busy', 'true')
    buttons.forEach(button => { button.disabled = true })
    progress.classList.remove('text-danger')
    try {
      progress.textContent = form.dataset.checking
      const response = await fetch(form.action, {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: new URLSearchParams(),
        credentials: 'same-origin',
        mode: 'same-origin',
        redirect: 'error'
      })
      if (!response.ok) throw new Error()
      const result = await response.json()
      if (result.success !== true) {
        progress.classList.add('text-danger')
        progress.textContent = result.error || form.dataset.error
        return
      }
      history.replaceState(null, '', location.pathname + location.search + '#ocn-components')
      location.reload()
    } catch {
      progress.classList.add('text-danger')
      progress.textContent = form.dataset.error
    } finally {
      buttons.forEach(button => { button.disabled = false })
      form.removeAttribute('aria-busy')
    }
  })
})()
