(() => {
  const panel = document.getElementById('ocn-backup-progress')
  if (!panel) return
  const message = panel.querySelector('[data-message]')
  const progress = panel.querySelector('progress')
  const poll = async () => {
    try {
      const response = await fetch(panel.dataset.url, {cache: 'no-store', redirect: 'error'})
      if (!response.ok) throw new Error()
      const job = await response.json()
      if (!['queued','pending','running','verifying','failed','ready'].includes(job.state)) throw new Error()
      message.textContent = panel.dataset[job.state]
      panel.dataset.state = job.state
      panel.querySelector('[data-files]').textContent = job.files || 0
      panel.querySelector('[data-files-total]').textContent = job.files_total || 0
      panel.querySelector('[data-tables]').textContent = (job.processed || 0) + '/' + (job.total || 0)
      const done = job.state === 'ready'
      const failed = job.state === 'failed'
      document.querySelectorAll('input[name="point_confirm"]').forEach(field => {
        if (field.dataset.target !== panel.dataset.target) return
        const button = field.form.querySelector('button[type="submit"]')
        if (!button.dataset.original) button.dataset.original = button.textContent
        button.disabled = !done && !failed
        const matching = done && job.target === field.dataset.target && job.revision === field.form.elements.revision.value
        button.textContent = matching ? panel.dataset.apply : button.disabled ? panel.dataset.wait : button.dataset.original
      })
      panel.classList.toggle('alert-danger', failed)
      panel.classList.toggle('alert-success', done)
      panel.classList.toggle('alert-info', !failed && !done)
      progress.hidden = failed
      const total = job.files_total + job.total
      if (done) {
        progress.max = progress.value = 1
        document.querySelectorAll('input[name="point_confirm"]').forEach(field => {
          if (field.dataset.target === job.target && field.form.elements.revision.value === job.revision && field.value !== job.point_confirm) {
            field.form.elements.confirm.checked = false
            field.value = job.point_confirm
          }
        })
      } else if (total > 0 && job.state === 'running') {
        progress.max = total
        progress.value = job.files + job.processed
      } else {
        progress.removeAttribute('value')
      }
      if (done || failed) return
    } catch {
      message.textContent = panel.dataset.retry
    }
    setTimeout(poll, 2000)
  }
  poll()
})()
