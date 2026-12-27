// Disposable RE2 only. Run through ocmod-live.ps1. No modification of the source ZIPs.
const {chromium}=require('playwright')
const assert=require('node:assert/strict')
const {execFileSync}=require('node:child_process')
const fs=require('node:fs'), path=require('node:path'), crypto=require('node:crypto')
const project=process.argv[2]
assert(/^re-xml3-[0-9a-f]{8}$/.test(project))
const from=process.argv[3]
assert(['1.0.0','1.1.0'].includes(from))
const root=path.resolve(__dirname,'../../re/build',project,'upload')
const work=path.resolve(__dirname,'../dist',project)
const base='http://localhost:4496/'
const code='ocn_theme_ai_simple'
const center='extension/ocn_updater/other/updater'
const hash=file=>crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex')
const cache=path.join(root,'extension/ocmod/system/engine/loader.php')
const zip=path.join(root,'system/storage/marketplace/'+code+'.ocmod.zip')
const sql=q=>execFileSync('php',['-r',`
  $db=new mysqli("127.0.0.1","root","opencart","opencart",4497);
  $result=$db->query($argv[1]);
  if ($result instanceof mysqli_result) while ($row=$result->fetch_row()) echo implode("\\t",$row),"\\n";
`,q],{encoding:'utf8'}).trim()
const digests={
  '1.0.0':'723031d43ab56a989150e4d3f1a4b360794eaa921b55509073918a9b260abfe5',
  '1.1.0':'426e6b1637c15ca86fce3f66f813624634609c14e66c8a4f0e8d49da1654ed8f',
  '1.2.0':'1af41ecc8cc0ba44f416fa8850c1973b440b96a2b0a3ef8db4218fe4bd3113cf'
}

async function run(){
  const nonce=crypto.randomBytes(16).toString('hex')
  const proof=path.join(root,nonce+'.css')
  fs.writeFileSync(proof,nonce,{flag:'wx'})
  try{assert.equal(await (await fetch(base+nonce+'.css',{redirect:'error'})).text(),nonce)}
  finally{fs.unlinkSync(proof)}
  for(const [version,digest] of Object.entries(digests)) assert.equal(hash(path.join(work,version+'.zip')),digest)
  const lib=path.join(root,'extension/ocn_updater/system/library')
  for(const name of ['components','ocmod','tree','package','schema','github']) {
    fs.copyFileSync(path.resolve(__dirname,'../ocn_updater.ocmod/system/library',name+'.php'),path.join(lib,name+'.php'))
  }
  const componentFile=path.join(lib,'components.php')
  const components=fs.readFileSync(componentFile,'utf8')
  const step="Ocmod::apply($j, $old, $new, $cancel || $j['undo']);"
  assert(components.includes(step))
  fs.writeFileSync(componentFile,components.replace(step,()=>step+
    "\n            if (is_file(DIR_STORAGE . 'xml3-interrupt')) { $this->query('COMMIT'); exit('xml3-interrupted'); }"))
  // Pin metadata and transport in this temporary shop. The Updater still
  // validates SHA-256 and package contents. No GitHub token in the fixture.
  const github=path.join(lib,'github.php')
  const source=fs.readFileSync(github,'utf8')
  const marker='private function request(string $url, $file = null): string {'
  assert(source.includes(marker))
  const asset='https://github.com/ruOpenCart/theme-ai-simple/releases/download/v1.2.0/'+code+'.ocmod.zip'
  const entry={version:'1.2.0',url:'https://github.com/ruOpenCart/theme-ai-simple/releases/tag/v1.2.0',asset,sha256:digests['1.2.0']}
  const meta={tag_name:'v1.2.0',prerelease:false,draft:false,assets:[{name:code+'.ocmod.zip',state:'uploaded',browser_download_url:asset,
    size:fs.statSync(path.join(work,'1.2.0.zip')).size,digest:'sha256:'+entry.sha256}]}
  fs.copyFileSync(path.join(work,'1.2.0.zip'),path.join(root,'system/storage/marketplace/target-xml3.zip'))
  fs.writeFileSync(github,source.replace(marker,()=>marker+`
    if ($url===self::CATALOG) {
      $packages=array_fill_keys($this->sources(),['error'=>'missing']);
      $packages['${code}']=json_decode('${JSON.stringify(entry)}',true);
      return json_encode(['format'=>1,'generated_at'=>gmdate('Y-m-d\\TH:i:s\\Z'),'packages'=>$packages]);
    }
    if ($url==='https://api.github.com/repos/ruOpenCart/theme-ai-simple/releases/latest') return '${JSON.stringify(meta)}';
    if ($url==='${asset}') {
      fwrite($file,file_get_contents(DIR_STORAGE.'marketplace/target-xml3.zip')); return '';
    }
    throw new RuntimeException('network');
  `))
  const browser=await chromium.launch({channel:'chrome'})
  try{
    const p=await browser.newPage()
    p.setDefaultTimeout(180000)
    await p.goto(base+'admin/')
    await p.fill('#input-username','admin')
    await p.fill('#input-password','admin')
    await p.click('button[type=submit]')
    await p.waitForURL(/user_token=/)
    const token=new URL(p.url()).searchParams.get('user_token')
    const url=route=>base+'admin/index.php?route='+route+'&user_token='+token
    const get=async route=>{
      const u=route.startsWith(base)?route:url(route)
      assert(u.startsWith(base+'admin/'))
      const json=await (await p.request.get(u,{timeout:180000})).json()
      assert(!json.error,JSON.stringify(json.error))
      return json
    }
    const reg=()=>sql("SELECT extension_install_id FROM oc_extension_install WHERE code='"+code+"'")
    if(!sql("SELECT 1 FROM oc_extension_install WHERE status=1 AND code='"+code+"'")){
      if(reg())await get('marketplace/installer.delete&extension_install_id='+reg())
      const response=await p.request.post(url('marketplace/installer.upload'),{multipart:{file:{
        name:code+'.ocmod.zip',mimeType:'application/zip',buffer:fs.readFileSync(path.join(work,from+'.zip'))
      }}})
      const upload=await response.json()
      assert(!upload.error,JSON.stringify(upload.error))
      let next='marketplace/installer.install&page=1&extension_install_id='+reg()
      for(let i=0;next && i<60;i++)next=(await get(next)).next?.replaceAll('&amp;','&')
      assert(!next)
      await get('extension/theme.install&extension='+code+'&code=ai_simple')
    }
    sql("UPDATE oc_setting SET value='ai_simple' WHERE store_id=0 AND `key`='config_theme'")
    sql("DELETE FROM oc_setting WHERE store_id=0 AND `key`='theme_ai_simple_status'")
    sql("INSERT INTO oc_setting(store_id,code,`key`,value,serialized) VALUES(0,'theme_ai_simple','theme_ai_simple_status','1',0)")
    // A previous browser timeout may have left an interrupted update for recovery.
    if(hash(zip)===digests['1.2.0']){
      await p.goto(url(center))
      const revision=await p.locator('tr[data-component="'+code+'"] form[data-action="restore"] input[name=revision]').getAttribute('value')
      await p.request.post(url(center+'.restore'),{form:{code,revision,confirm:1},timeout:180000})
    }
    const mod=()=>sql("SELECT modification_id FROM oc_modification WHERE code='"+code+"'")
    const id=mod()
    assert.match(id,/^\d+$/)
    const refresh=()=>get('marketplace/modification.refresh')
    const status=async on=>{
      await get('marketplace/modification.'+(on?'enable':'disable')+'&modification_id='+id)
      await refresh()
    }
    assert.equal(hash(zip),digests[from])
    await status(true)
    const order=sql('SELECT modification_id FROM oc_modification ORDER BY name')
    const previous=hash(cache)
    const row=p.locator('tr[data-component="'+code+'"]')
    const action=async (key,blocked=false)=>{
      const form={code}
      if(key!=='refresh'){
        form.revision=await row.locator('form[data-action="'+key+'"] input[name=revision]').getAttribute('value',{timeout:6000})
        if(key!=='preview')form.confirm=1
      }
      const response=await p.request.post(url(center+'.'+key),{form,maxRedirects:0,timeout:180000})
      assert.equal(response.status(),303,key)
      await p.goto(url(center))
      assert(await row.isVisible())
      const errors=await p.locator('#content .alert-danger').allTextContents()
      console.log(key,(await row.innerText()).slice(0,110),errors.map(e=>e.trim().slice(0,160)))
      assert.equal(errors.length>0,blocked,key)
    }
    async function verify(version,enabled){
      assert.equal(hash(zip),digests[version])
      assert.equal(mod(),id)
      assert.equal(sql('SELECT modification_id FROM oc_modification ORDER BY name'),order)
      assert.equal(sql('SELECT version,status FROM oc_modification WHERE modification_id='+id),version+'\t'+Number(enabled))
      assert.equal(sql("SELECT value FROM oc_setting WHERE `key`='config_maintenance'"),'0')
      assert.equal(fs.existsSync(cache),enabled)
      if(enabled){
        const digest=hash(cache)
        // 1.1.0 and 1.2.0 differ only in the XML version, 1.0.0 has a different body.
        assert.equal(digest===previous,version===from || from==='1.1.0')
        const response=await p.request.get(base,{headers:{'X-OCN-Data':'1'},timeout:180000})
        assert.equal(response.status(),200)
        assert.equal(typeof await response.json(),'object')
        await refresh()
        assert.equal(hash(cache),digest,'Native OpenCart generated a different cache')
      }
      console.log('Verified',version,enabled?'active':'disabled')
    }
    async function interrupt(key){
      // Simulate an implicit COMMIT in an unrelated PHP shutdown callback.
      const marker=path.join(root,'system/storage/xml3-interrupt')
      const revision=await row.locator('form[data-action="'+key+'"] input[name=revision]').getAttribute('value')
      fs.writeFileSync(marker,'1',{flag:'wx'})
      try{
        const response=await p.request.post(url(center+'.'+key),{form:{code,revision,confirm:1},maxRedirects:0,timeout:180000})
        assert.equal(await response.text(),'xml3-interrupted')
      } finally {fs.unlinkSync(marker)}
      assert.equal(hash(cache)===previous,key==='restore')
      assert.equal(sql("SELECT COUNT(*) FROM oc_ocn_snapshots WHERE slot='pending'"),'1')
      await p.goto(url(center))
      await action('restore')
      await verify(from,true)
      assert.equal(sql("SELECT COUNT(*) FROM oc_ocn_snapshots WHERE slot='pending'"),'0')
      console.log('Verified recovery after interrupted '+key)
    }
    for(const mode of ['light','dark']){
      await p.evaluate(m=>localStorage.setItem('ocn.admin.appearance:/admin/',m),mode)
      await p.goto(url(center))
      assert.equal(await p.locator('html').getAttribute('data-bs-theme'),mode)
      await action('refresh')
      if(mode==='light'){
        sql("UPDATE oc_modification SET xml=CONCAT(xml,' ') WHERE modification_id="+id)
        try{await action('preview',true)}finally{sql("UPDATE oc_modification SET xml=LEFT(xml,CHAR_LENGTH(xml)-1) WHERE modification_id="+id)}
        assert.equal(hash(cache),previous)
      }
      await action('preview')
      if(mode==='light' && from==='1.0.0'){
        await interrupt('update')
        await action('preview')
      }
      await action('update')
      await verify('1.2.0',true)
      if (mode==='dark' && from==='1.0.0') await interrupt('restore')
      else {
        await action('restore')
        await verify(from,true)
      }
    }
    await status(false)
    await action('refresh')
    await action('preview')
    await action('update')
    await verify('1.2.0',false)
    await action('restore')
    await verify(from,false)
    assert.equal(fs.statSync(path.join(root,'system/storage/logs/error.log')).size,0)
  } finally {
    fs.writeFileSync(componentFile,components)
    fs.writeFileSync(github,source)
    await browser.close()
  }
}
run().catch(e=>{console.error(String(e.stack).split('Call log:')[0].replace(/user_token=[a-z0-9]+/ig,'[redacted]'));process.exitCode=1})
