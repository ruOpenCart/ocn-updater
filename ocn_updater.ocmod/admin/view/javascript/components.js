(() => {
  const form = document.getElementById('ocn-component-refresh')
  if (!form || !window.fetch) return
  const section = document.getElementById('ocn-components')
  const rows = [...section.querySelectorAll('tr[data-component]')]
  const progress = form.querySelector('[role=status]')
  const buttons = [...section.querySelectorAll('button[type=submit]')]

  form.addEventListener('submit', async event => {
    event.preventDefault()
    if (form.hasAttribute('aria-busy')) return
    form.setAttribute('aria-busy', 'true')
    buttons.forEach(button => { button.disabled = true })
    progress.classList.remove('text-danger')
    try {
      for (const [index, row] of rows.entries()) {
        const code = row.dataset.component
        progress.textContent = form.dataset.checking + ' ' + (index + 1) + '/' + rows.length + ' · ' + code
        const response = await fetch(form.action, {
          method: 'POST',
          headers: { 'X-Requested-With': 'XMLHttpRequest' },
          body: new URLSearchParams({ code }),
          credentials: 'same-origin',
          mode: 'same-origin',
          redirect: 'error'
        })
        if (!response.ok) throw new Error()
        const result = await response.json()
        if (result.success !== true) {
          if (typeof result.error === 'string') {
            progress.classList.add('text-danger')
            progress.textContent = result.error
            return
          }
          throw new Error()
        }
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
