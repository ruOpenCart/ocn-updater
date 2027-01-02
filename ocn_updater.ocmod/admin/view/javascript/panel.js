(() => {
  const tabs = [...document.querySelectorAll('a[id^="ocn-tab-"]')]
  const panels = new Map(tabs.map(tab => [tab, document.getElementById(tab.hash.slice(1))]))
  if (tabs.length && tabs.every(tab => panels.get(tab))) {
    tabs[0].parentElement.setAttribute('role', 'tablist')
    const select = () => {
      const hash = location.hash
      const target = document.getElementById(hash.slice(1))
      const active = tabs.find(tab => tab.hash === hash || (target && panels.get(tab).contains(target)))
        || (hash === '#ocn-backup-progress' && target?.dataset.target === 're' ? tabs[1] : tabs[0])
      for (const tab of tabs) {
        const panel = panels.get(tab)
        tab.setAttribute('role', 'tab')
        tab.setAttribute('aria-controls', panel.id)
        tab.setAttribute('aria-selected', String(tab === active))
        tab.tabIndex = tab === active ? 0 : -1
        tab.classList.toggle('active', tab === active)
        panel.setAttribute('role', 'tabpanel')
        panel.setAttribute('aria-labelledby', tab.id)
        panel.tabIndex = 0
        panel.hidden = tab !== active
      }
    }
    const navigate = tab => {
      if (location.hash !== tab.hash) history.pushState(null, '', location.pathname + location.search + tab.hash)
      select()
      tab.focus()
    }
    for (const [index, tab] of tabs.entries()) {
      tab.addEventListener('click', event => {
        if (event.button || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return
        event.preventDefault()
        navigate(tab)
      })
      tab.addEventListener('keydown', event => {
        const offset = {ArrowLeft: index - 1, ArrowRight: index + 1, Home: 0, End: tabs.length - 1}[event.key]
        if (offset === undefined) return
        event.preventDefault()
        const next = tabs[(offset + tabs.length) % tabs.length]
        navigate(next)
      })
    }
    addEventListener('hashchange', select)
    select()
  }

  for (const form of document.querySelectorAll('[data-updater-confirm]')) {
    const dialog = form.closest('dialog')
    const submit = dialog.querySelector('[data-updater-submit]')
    const update = () => {
      submit.disabled = !form.checkValidity() || submit.dataset.waiting === '1' || form.dataset.submitted === '1'
    }
    form.addEventListener('change', update)
    form.addEventListener('ocn:point', update)
    dialog.addEventListener('keydown', event => {
      if (event.key !== 'Tab') return
      const stops = [...dialog.querySelectorAll('button, input, a[href], [tabindex="0"]')]
        .filter(element => !element.disabled && element.tabIndex >= 0 && element.getClientRects().length)
      const first = stops[0]
      const last = stops.at(-1)
      const boundary = event.shiftKey ? first : last
      if (!boundary || document.activeElement !== boundary) return
      event.preventDefault()
      const next = event.shiftKey ? last : first
      next.focus()
    })
    dialog.addEventListener('close', () => {
      // Keep the selected point and revision but require fresh consent when reopened.
      for (const field of form.querySelectorAll('input[type=checkbox]')) field.checked = false
      update()
    })
    form.addEventListener('submit', event => {
      if (submit.disabled) {
        event.preventDefault()
        return
      }
      form.dataset.submitted = '1'
      update()
    })
    addEventListener('pageshow', () => {
      delete form.dataset.submitted
      update()
    })
    update()
  }
})()
