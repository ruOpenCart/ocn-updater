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
const tmpXml = 'system/re6-qa.ocmod.xml'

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
const bridge = JSON.parse(shell(['php', '-r', 'echo json_encode(require "extension/ocn_updater/system/library/patch6.php");']))
const paths = Object.keys(bridge.files)
for (const path of paths) {
  assert.equal(fileHash(path), bridge.files[path].from, path + ' published RE5')
  const bytes = !commit ? Buffer.from(bridge.files[path].data, 'base64') : execFileSync('git', ['cat-file', 'blob', commit + ':upload/' + path])
  assert.equal(sha(bytes), bridge.files[path].to, path + ' reviewed RE6')
}
const originalManifest = fileHash(manifest)

sql("SET SESSION sql_mode=''; INSERT INTO oc_language (name,code,locale,extension,status) " +
  "SELECT 'English','en-gb','en-gb,en','opencart',1 WHERE NOT EXISTS (SELECT 1 FROM oc_language WHERE code='en-gb'); " +
  "UPDATE oc_language SET status=1 WHERE code='en-gb'; SET @en=(SELECT language_id FROM oc_language WHERE code='en-gb'); " +
  "INSERT INTO oc_product_description (product_id,language_id,name,description,tag,meta_title,meta_description,meta_keyword) " +
  "VALUES (40,@en,'RE6 QA English name','English description','','English meta title','','') ON DUPLICATE KEY UPDATE name=VALUES(name); " +
  "UPDATE oc_product_description SET name='RE6 QA Russian translation' WHERE product_id=40 AND language_id<>@en; " +
  "UPDATE oc_setting SET value='RE6 QA Owner' WHERE store_id=0 AND oc_setting.key='config_owner'")
function seedOrder(label) {
  assert(['before', 'after'].includes(label))
  sql("SET SESSION sql_mode=''; START TRANSACTION;" +
    " INSERT INTO oc_order SET firstname='QA',lastname='RE6',email='re6@example.test',total=123.45," +
    " currency_code='RUB',currency_value=1,date_added=NOW(),date_modified=NOW();" +
    " INSERT INTO oc_order_product SET order_id=LAST_INSERT_ID(),product_id=40,name='QA " + label +
    "',quantity=1,total=123.45; COMMIT")
}
seedOrder('before')
const table = (name, ordering) => sha(sql('SELECT * FROM oc_' + name + ' ORDER BY ' + ordering))
const orderHashes = () => [table('order', 'order_id'), table('order_product', 'order_product_id')]
const dataHashes = () => [
  table('language', 'language_id'), table('product_description', 'product_id,language_id'),
  table('information_description', 'information_id,language_id'),
  table('extension_install', 'extension_install_id'),
  sha(sql("SELECT * FROM oc_setting WHERE oc_setting.key IN ('config_owner','config_language_catalog','config_language_admin','config_theme','config_maintenance') ORDER BY setting_id"))
]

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
    const shop = await browser.newPage()
    async function storefront() {
      for (const theme of ['basic', 'ai_simple']) {
        sql("UPDATE oc_setting SET value='" + theme + "' WHERE store_id=0 AND oc_setting.key='config_theme'")
        const response = await shop.goto(base)
        assert.equal(response.status(), 200)
        assert.doesNotMatch(await shop.locator('body').innerText(), /Fatal error|Parse error|Uncaught (Error|Exception)/)
      }
      sql("UPDATE oc_setting SET value='basic' WHERE store_id=0 AND oc_setting.key='config_theme'")
    }

    await storefront()
    const data = dataHashes()
    await center()
    assert.equal((await diagnostics()).preflight.modules, true)
    assert.equal(await form('apply').count(), 1)
    const changed = 'system/startup.php'
    shell(['sh', '-ec', 'cp "$1" /tmp/re6-event-qa.php; printf "\n" >> "$1"', 'sh', changed])
    try {
      await center()
      assert.equal(await form('apply').count(), 0)
      assert.equal((await diagnostics()).preflight.files.changed_or_unreadable, 1)
    } finally {
      shell(['sh', '-ec', 'mv /tmp/re6-event-qa.php "$1"', 'sh', changed])
    }
    try {
      shell(['sh', '-ec', 'cat > "$1"', 'sh', tmpXml],
        '<modification><name>RE6 QA</name><file path="system/startup.php"><operation/></file></modification>')
      await center()
      assert.equal(await form('apply').count(), 0)
      assert.equal((await diagnostics()).preflight.ocmod, false)
    } finally {
      shell(['rm', '--', tmpXml])
    }
    for (const active of [false, true]) {
      if (active) shell(['sh', '-ec', 'cat > "$1"', 'sh', tmpXml],
        '<modification><name>RE6 QA unrelated</name><file path="catalog/controller/common/home.php"><operation/></file></modification>')
      const orders = orderHashes()
      await center()
      await change('apply')
      const updated = await diagnostics()
      assert.equal(updated.versions.re, bridge.to)
      assert.equal(updated.preflight.files.changed_or_unreadable, 0)
      for (const path of paths) assert.equal(fileHash(path), bridge.files[path].to, path)
      assert.deepEqual(orderHashes(), orders)
      assert.deepEqual(dataHashes(), data)
      await storefront()
      seedOrder('after')
      const afterOrders = orderHashes()
      assert.notDeepEqual(afterOrders, orders)

      await center()
      await change('rollback')
      assert.equal((await diagnostics()).versions.re, bridge.from)
      for (const path of paths) assert.equal(fileHash(path), bridge.files[path].from, path)
      assert.equal(fileHash(manifest), originalManifest)
      assert.deepEqual(orderHashes(), afterOrders)
      assert.deepEqual(dataHashes(), data)
      await storefront()
      assert.equal(sql('SELECT phase FROM oc_ocn_updater WHERE id=5'), 'rolled_back')
      if (active) shell(['rm', '--', tmpXml])
    }
    const stableOrders = orderHashes()
    shell(['sh', '-ec', 'cp -r extension/ocn_updater/system/library /tmp/trusted; cp -r /tmp/trusted /tmp/fault; cat > /tmp/stop.php'],
      require('node:fs').readFileSync(__dirname + '/re6-stop.php'))
    for (const direction of ['apply', 'rollback']) {
      for (let step = 0; step <= paths.length + 1; step++) {
        if (direction === 'rollback') {
          await center()
          await change('apply')
        }
        shell(['sh', '-ec', 'export OCN_TEST_SHOP="$1"; result=0; php /tmp/stop.php "$2" "$3" || result=$?; test "$result" = 73', 'sh', project, String(step), direction])
        const interrupted = await diagnostics()
        assert.equal(interrupted.preflight.phase, direction === 'apply' ? 'applying' : 'undoing')
        assert.equal(interrupted.preflight.restore, 'admin_or_cli')
        if (step === 0) {
          await center()
          await change('rollback')
        } else {
          shell(['sh','-ec','cd admin; php /tmp/trusted/recover.php --tested-backup-and-confirm-core-recovery'])
        }
        assert.equal(fileHash(manifest), originalManifest)
        const hashes = JSON.parse(shell(['php','-r',
          '$p=require "/tmp/trusted/patch6.php";foreach ($p["files"] as $k=>$v) $a[$k]=is_file($k)?hash_file("sha256",$k):null;echo json_encode($a);']))
        for (const path of paths) assert.equal(hashes[path], bridge.files[path].from, path)
        assert.equal(sql('SELECT phase FROM oc_ocn_updater WHERE id=5'), 'rolled_back')
      }
      assert.deepEqual(dataHashes(), data)
      assert.deepEqual(orderHashes(), stableOrders)
      console.log('PASS interruptions', direction, paths.length + 2)
    }
    console.log('PASS RE5 → RE6 → RE5, exact core and inventory, active OCMOD preflight, Basic and AI Simple, languages, orders and settings')
  } finally {
    await browser.close()
  }
}

run().catch(error => { console.error(error.message, error.stack?.split('\n').filter(s => s.includes('re6-live.cjs'))); process.exitCode = 1 })
