const assert = require('node:assert/strict')
const { execFileSync } = require('node:child_process')
const { createHash } = require('node:crypto')
const { existsSync } = require('node:fs')
const { chromium } = require('playwright')

const [, , project, commit] = process.argv
assert.match(project, /^ocn-updater-21350-[a-f0-9]{8}$/)
if (commit) assert.match(commit, /^[a-f0-9]{7,40}$/)
const web = project + '-web-1'
const db = project + '-db-1'
const base = 'http://localhost:21350/'
const route = 'extension/ocn_updater/other/updater'
const manifest = 'system/ocn-integrity.json'
const tmpXml = 'system/qa-conflict.ocmod.xml'

const docker = (args, input) => execFileSync('docker', args, { input, encoding: 'utf8' }).trimEnd()
const shell = (args, input) => docker(['exec', '-i', '-u', 'www-data', '-w', '/var/www/html', web, ...args], input)
const sql = statement => docker(['exec', '-i', db, 'sh', '-ec',
  'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mariadb -uroot --default-character-set=utf8mb4 -BN opencart'], statement + ';\n')
const sha = bytes => createHash('sha256').update(bytes).digest('hex')
const fileHash = path => shell(['sh', '-ec', 'if test -f "$1"; then sha256sum "$1" | cut -d " " -f1; fi', 'sh', path]) || null

for (const [container, internal, port] of [[web, '80/tcp', 21350], [db, '3306/tcp', 21351]]) {
  assert.equal(docker(['inspect', '--format', '{{ index .Config.Labels "com.docker.compose.project" }}', container]), project)
  assert.equal(docker(['port', container, internal]), '127.0.0.1:' + port)
}
const bridge = JSON.parse(shell(['php', '-r', 'echo json_encode(require "extension/ocn_updater/system/library/patch5.php");']))

const lib = 'extension/ocn_updater/system/library'
const event = 'system/engine/event.php'
const dbFile = 'system/library/db.php'
const cache = 'extension/ocmod/' + event
const phase = () => sql('SELECT phase FROM oc_ocn_updater WHERE id=4')
const point = () => sql('SELECT phase,checksum FROM oc_ocn_updater WHERE id=4')
const original = fileHash(manifest)
const between = Object.keys(bridge.files).indexOf(dbFile) + 1
assert.equal(Object.keys(bridge.files)[between], event)
const stop = action => shell(['sh','-ec','export OCN_TEST_SHOP="$1"; result=0; php /tmp/stop.php "$2" "$3" || result=$?; test "$result" = 73','sh',project,String(between),action])
const cli = (status=0) => shell(['sh','-ec','cd admin; result=0; php /tmp/trusted/recover.php --tested-backup-and-confirm-core-recovery 2>&1 || result=$?; test "$result" = "$1"','sh', String(status)])
const stage = () => shell(['sh','-ec','mkdir -p /tmp/trusted /tmp/fault; cp -r "$1"/. /tmp/trusted/; cp -r /tmp/trusted/. /tmp/fault/; cat >/tmp/stop.php','sh',lib], require('node:fs').readFileSync(__dirname+'/re6-stop.php'))
const restored = () => {
  assert.equal(phase(), 'rolled_back')
  assert.equal(fileHash(manifest), original)
  for (const [path, item] of Object.entries(bridge.files)) assert.equal(fileHash(path), item.from, path)
}
function conflict(path) {
  assert.equal(fileHash(path), null)
  if (path === cache) shell(['sh','-ec','mkdir -p extension/ocmod/system/engine; cp "$1" "$2"; echo "// QA" >> "$2"','sh',event,path])
  else shell(['sh','-ec','cat > "$1"','sh',path],'<modification><name>QA conflict</name><file path="system/engine/event.php"><operation/></file></modification>')
  return fileHash(path)
}
async function run() {
  const browser = await chromium.launch(
    process.platform === 'win32' && !existsSync(chromium.executablePath()) ? { channel: 'msedge' } : {}
  )
  try {
    const admin = await browser.newPage()
    await admin.goto(base + 'admin/')
    await admin.locator('#input-username').fill('admin')
    await admin.locator('#input-password').fill('admin')
    await admin.locator('button[type=submit]').click()
    await admin.waitForURL(/user_token=/)
    const token = new URL(admin.url()).searchParams.get('user_token')
    assert(token)
    const url = action => base + 'admin/index.php?' + new URLSearchParams({
      route: action ? route + '.' + action : route, user_token: token
    })
    const form = action => admin.locator('form[action*="updater.' + action + '"]')
    async function center() {
      assert.equal((await admin.goto(url())).status(), 200)
      assert.equal(await admin.locator('#updater-checks').count(), 1)
    }
    async function diagnostics() {
      const response = await admin.request.get(url('diagnostics'))
      assert.equal(response.status(), 200)
      const report = await response.json()
      assert.equal(report.format, 2)
      assert.equal(report.requirements.php_8_1, true)
      assert(!JSON.stringify(report).includes(token))
      assert(!JSON.stringify(report).includes('re6@example.test'))
      return report
    }
    async function change(action) {
      const revision = await form(action).locator('input[name=revision]').getAttribute('value', { timeout: 5000 })
      assert.match(revision, /^[a-f0-9]{64}$/)
      const response = await admin.request.post(url(action), {
        form: { revision, confirm: '1' }, maxRedirects: 0, timeout: 180000
      })
      assert.equal(response.status(), 303, action)
      await center()
      const errors = await admin.locator('#content .alert-danger:visible').allTextContents()
      assert.equal(errors.length, 0, errors.join(' '))
      assert(await admin.locator('#content .alert-success:visible').count())
    }

    const http = async () => {
      const res = await admin.request.get(base)
      const body = await res.text()
      console.log('HTTP', res.status(), 'profiling error', body.includes('profiling()'))
      return [res.status(),body]
    }
    await center()
    stage()
    await change('apply')
    stop('rollback')
    assert.equal(fileHash(dbFile), bridge.files[dbFile].from)
    assert.equal(fileHash(event), bridge.files[event].to)
    const [oldStatus,oldBody] = await http()
    const log = shell(['php','-r','require "admin/config.php";echo (int)str_contains((string)@file_get_contents(DIR_LOGS."error.log"),"profiling()");'])
    assert(oldBody.includes('profiling()') || log === '1', 'Missing profiling() error, status ' + oldStatus)
    console.log('Before: broken DB/Event pair confirmed')
    cli()
    restored()
    for (const path of [cache,tmpXml]) {
      stop('apply')
      const digest = conflict(path)
      cli()
      assert.equal(phase(),'rolled_back')
      assert.equal(fileHash(path),digest)
      shell(['rm','--',path])
      restored()
      console.log('Before: recovery incorrectly succeeded with',path)
    }
    await center()
    await change('apply')
    stop('rollback')
    shell(['sh','-ec','cat > "$1/updater.php"','sh',lib],require('node:fs').readFileSync(__dirname+'/../ocn_updater.ocmod/system/library/updater.php'))
    stage()
    cli()
    restored()
    console.log('After: CLI repaired the old split DB/Event pair')
    for (const action of ['apply','rollback']) {
      for (const path of [cache,tmpXml]) {
        if (action === 'rollback') { await center(); await change('apply') }
        stop(action)
        assert.equal(fileHash(dbFile), bridge.files[dbFile].to)
        assert.equal(fileHash(event), bridge.files[event].from)
        const [status,body] = await http()
        assert(status < 500 && !/profiling\(\)|Fatal error/.test(body))
        await center()
        const saved = point()
        const digest = conflict(path)
        await center()
        assert.equal(await form('rollback').count(),0)
        assert.equal((await diagnostics()).preflight.ocmod,false)
        cli(3)
        assert.equal(point(),saved)
        assert.equal(fileHash(path),digest)
        shell(['rm','--',path])
        if (action === 'rollback') cli()
        else { await center(); await change('rollback') }
        restored()
        console.log('After: blocked conflict, restored',action,path)
      }
    }
  } finally { await browser.close() }
}
run().catch(error => { console.error(error.message, error.stack?.split('\n').filter(s=>s.includes('re5-recovery.cjs'))); process.exitCode=1 })
