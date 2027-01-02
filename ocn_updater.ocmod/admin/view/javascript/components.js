(() => {
  const plan = document.getElementById('ocn-plan')
  if (plan && plan.elements) {
    const update = () => {
      plan.querySelector('button').disabled = !document.querySelector('input[form="ocn-plan"]:checked')
    }
    document.addEventListener('change', update)
    update()
  }
  if (!window.fetch) return
  const forms = [...document.querySelectorAll('form[data-updater-refresh]')]
  let checking = false
  for (const form of forms) form.addEventListener('submit', async event => {
    event.preventDefault()
    if (checking) return
    checking = true
    const buttons = [...document.querySelectorAll('#ocn-components button[type=submit]:not(:disabled), #ocn-version button[type=submit]:not(:disabled)')]
    const progress = form.querySelector('[role=status]')
    form.setAttribute('aria-busy', 'true')
    buttons.forEach(button => { button.disabled = true })
    progress.classList.remove('text-danger')
    try {
      progress.textContent = form.dataset.checking
      const response = await fetch(form.action, {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: new URLSearchParams(new FormData(form)),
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
      const anchor = form.closest('[data-updater-panel]').id
      history.replaceState(null, '', location.pathname + location.search + '#' + anchor)
      location.reload()
    } catch {
      progress.classList.add('text-danger')
      progress.textContent = form.dataset.error
    } finally {
      checking = false
      buttons.forEach(button => { button.disabled = false })
      form.removeAttribute('aria-busy')
    }
  })
})()
