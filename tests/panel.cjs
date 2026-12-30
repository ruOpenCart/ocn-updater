const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const base = 'http://shop/admin/index.php?route=';
const route = 'extension/ocn_updater/other/updater';
const state = process.argv[2];
async function login(browser,user) {
  const page = await browser.newPage({viewport:{width:390,height:844}});
  const login = await (await page.request.get(base+'common/login')).text();
  const token = login.match(/login_token=([a-zA-Z0-9]+)/)[1];
  const r = await (await page.request.post(base+'common/login.login&login_token='+token,
    {form:{username:user,password:process.env.TEST_PASSWORD}})).json();
  const auth = r.redirect.match(/user_token=([a-zA-Z0-9]+)/)[1];
  return [page,(method='',language='en-gb')=>base+route+method+'&language='+language+'&user_token='+auth];
}
(async()=>{
  const executablePath = '/ms-playwright/'+require('node:fs').readdirSync('/ms-playwright').find(s=>s.startsWith('chromium-'))+'/chrome-linux64/chrome';
  const browser = await chromium.launch({executablePath});
  try {
    const [page,url] = await login(browser,'admin');
    page.setDefaultTimeout(12000);
    for (const language of ['en-gb','ru-ru']) {
      await page.context().addCookies([{name:'language',value:language,url:'http://shop/'}]);
      await page.goto(url('',language));
      const box = page.locator('#backup-task');
      if (!await box.count()) throw new Error('Missing Updater form: '+(await page.title()).slice(0,90));
      assert.equal(await box.getAttribute('data-task'),state);
      const label = (await box.innerText()).trim();
      assert.ok(language==='ru-ru'?/[а-я]/i.test(label):!/[а-я]/i.test(label)&&/[a-z]/i.test(label),'localization '+language+' '+label.slice(0,60));
    }
    if (state==='done') return console.log('PASS done RU/EN');
    const box = page.locator('#backup-task');
    const action = url('.backupTask');
    const revision = await box.locator('[name=revision]').inputValue();
    const operation = state==='recover'?'recover':'install';
    const form = {revision,operation,confirm:'1',offline:'1'};
    if (process.argv[3]==='guards') {
      const [viewer,other] = await login(browser,'observer');
      await viewer.goto(other());
      assert.equal(await viewer.locator('#backup-task form').count(),0);
      assert.equal((await viewer.request.post(other('.backupTask'),{form,maxRedirects:0})).status(),403);
      assert.equal((await page.request.get(action,{maxRedirects:0})).status(),405);
      for (const patch of [{revision:'wrong'},{confirm:'0'},{offline:'0'},{operation:'recover'}]) {
        await page.request.post(action,{form:{...form,...patch}});
        await page.goto(url());
        assert.equal(await box.getAttribute('data-task'),'ready');
      }
      console.log('PASS permissions GET revision confirmations operation');
    }
    await box.locator('summary').click();
    if (process.argv[3]==='guards' || state==='recover') {
      await page.setViewportSize({width:1728,height:1266});
      await page.mouse.move(0,0);
      await page.locator('tr[data-component=ocn_backup]').screenshot({path:'/shots/'+state+'.png'});
      await page.setViewportSize({width:390,height:844});
    }
    await box.locator('[name=offline]').check();
    await box.locator('[name=confirm]').check();
    await Promise.all([page.waitForNavigation(),box.locator('button').click()]);
    assert.equal(await box.getAttribute('data-task'),'queued');
    await page.request.post(action,{form});
    await page.goto(url());
    assert.equal(await box.getAttribute('data-task'),'queued');
    console.log('PASS RU/EN '+operation+' submitted via admin, duplicate ignored');
  } finally {await browser.close();}
})().catch(e=>{console.error(e.message.replace(/user_token=[^&\s]+/g,'[redacted]').slice(0,340));process.exitCode=1;});
