// node tests/ui/components.cjs — no network, browser or server required
const { strict: assert } = require('node:assert')
const fs = require('node:fs')
const vm = require('node:vm')
const source = fs.readFileSync(require.resolve('../../ocn_updater.ocmod/admin/view/javascript/components.js'), 'utf8')

async function test(fail) {
  const calls = []
  const buttons = [{ disabled: false }, { disabled: false }]
  const rows = ['re', 'ocn_slider', 'ocn_wall'].map(component => ({ dataset: { component } }))
  const progress = { classList: { remove() {}, add() {} } }
  let submit, busy, reloaded, anchor
  const form = {
    action: 'local/refresh',
    dataset: { checking: 'Checking', error: 'Failed' },
    addEventListener(event, callback) { assert.equal(event, 'submit'); submit = callback },
    querySelector: () => progress,
    hasAttribute: () => !!busy,
    setAttribute() { busy = true },
    removeAttribute() { busy = false }
  }
  const section = { querySelectorAll: selector => selector.startsWith('tr') ? rows : buttons }
  const fetch = async (url, args) => {
    assert.equal(url, form.action)
    assert.equal(args.method, 'POST')
    assert.equal(args.mode, 'same-origin')
    assert.equal(args.redirect, 'error')
    assert.equal(args.headers['X-Requested-With'], 'XMLHttpRequest')
    assert.ok(buttons.every(button => button.disabled))
    calls.push(args.body.get('code'))
    return { ok: true, json: async () => fail ? { error: 'Busy' } : { success: true } }
  }
  vm.runInNewContext(source, {
    document: { getElementById: id => id === 'ocn-component-refresh' ? form : section },
    window: { fetch }, fetch, URLSearchParams,
    location: { pathname: '/admin/index.php', search: '?route=test', reload() { reloaded = true } },
    history: { replaceState(_a, _b, url) { anchor = url } }
  })
  assert.deepEqual(calls, [])
  const event = { preventDefault() {} }
  await Promise.all([submit(event), submit(event)])
  assert.ok(buttons.every(button => !button.disabled))
  assert.deepEqual(calls, fail ? ['re'] : ['re', 'ocn_slider', 'ocn_wall'])
  if (fail) {
    assert.equal(progress.textContent, 'Busy')
    assert.ok(!reloaded)
  } else {
    assert.ok(reloaded)
    assert.equal(anchor, '/admin/index.php?route=test#ocn-components')
  }
}

Promise.all([test(false), test(true)]).then(() => console.log('Component refresh UI passed'))
