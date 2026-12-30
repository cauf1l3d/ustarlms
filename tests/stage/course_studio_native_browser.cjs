// Real native Moodle, YUI/AMD, headers and Studio API; synthetic identities/content only.
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict');
const {chromium}=require('../mobile/node_modules/playwright');
const root=path.resolve(__dirname,'../..'),art=path.join(root,'artifacts');
const base='http://127.0.0.1:8087',url=base+'/local/ustar/course_studio.php';
function cookies(){return fs.readFileSync(art+'/shell-cookies.txt','utf8').split('\n').filter(l=>l && (!l.startsWith('#')||l.startsWith('#HttpOnly_'))).map(line=>{
 const httpOnly=line.startsWith('#HttpOnly_');const [domain,,cookiepath,secure,,name,value]=line.replace(/^#HttpOnly_/,'').split('\t');
 return {domain,path:cookiepath,name,value,httpOnly,secure:secure==='TRUE'};
});}
async function evalDenied(frame){
 // CDP evaluation bypasses unsafe-eval by default. Exercise CSP from a real input event,
 // after returning from evaluation, rather than a script synchronously inserted by CDP.
 await frame.evaluate(()=>{const b=document.createElement('button');b.id='ustar-csp-probe';b.textContent='CSP probe';b.style.cssText='position:fixed;top:4px;right:4px;z-index:2147483647';b.addEventListener('click',()=>{try{Function('return 1')();window.__ustarEvalResult='allowed'}catch(e){window.__ustarEvalResult=e.name}});document.body.append(b);});
 await frame.locator('#ustar-csp-probe').click();
 const result=await frame.evaluate(()=>window.__ustarEvalResult);
 await frame.locator('#ustar-csp-probe').evaluate(el=>el.remove());return result;
}
(async()=>{
 const browser=await chromium.launch({headless:true});const errors=[],resourceErrors=[];const evidence={native:true,api:'real',policy_unchanged:true};
 try{
  const context=await browser.newContext({viewport:{width:1440,height:1000}});await context.addCookies(cookies());
  const page=await context.newPage();page.on('pageerror',e=>errors.push({message:e.message,stack:e.stack}));page.on('console',m=>{if(m.type()==='error'&&m.text().includes('Not allowed to load local resource'))resourceErrors.push(m.text());});
  const response=await page.goto(url);assert.equal(response.status(),200);
  const csp=response.headers()['content-security-policy'];evidence.csp=csp;
  assert(csp.includes("script-src 'self' 'unsafe-inline'"));assert(!csp.includes("'unsafe-eval'"));
  await page.waitForFunction(()=>document.querySelector('.workspace')?.inert===false);
  evidence.yui=await page.evaluate(()=>({one:typeof window.Y?.one,explicitGlobal:window.YUI_config?.global===window}));
  evidence.errors=errors;fs.writeFileSync(art+'/studio-native-browser.json',JSON.stringify(evidence,null,2));
  assert.deepEqual(errors,[],'Native Moodle JS must initialise without CSP/YUI errors');
  assert.equal(evidence.yui.one,'function');assert(evidence.yui.explicitGlobal,'YUI receives window before bootstrap');
  assert.equal(await page.locator('meta[name="ustar-head-sentinel"]').getAttribute('content'),'preserved');
  assert.equal(await evalDenied(page),'EvalError','Strict parent CSP still refuses eval');
  const png=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGNQWOUAAAH4AQupjECUAAAAAElFTkSuQmCC','base64');
  await page.locator('#image-file').setInputFiles({name:'preview.png',mimeType:'image/png',buffer:png});
  await page.waitForFunction(()=>{const im=document.querySelector('#editor-content img');return im?.complete&&im.naturalWidth===1;});
  await page.locator('#font-file').setInputFiles({name:'preview.ttf',mimeType:'font/ttf',buffer:fs.readFileSync('/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf')});
  await page.waitForFunction(()=>document.querySelector('#paper').style.fontFamily.includes('RCFont'));
  const saved=page.waitForResponse(r=>{try{return r.url().includes('/course_studio_api.php?')&&r.request().method()==='POST'&&JSON.parse(r.request().postData()||'{}').course?.data?.pages.some(p=>p.html.includes('Native CSP lesson'));}catch{return false;}},{timeout:45000});
  await page.locator('#editor-content').evaluate(el=>{el.insertAdjacentHTML('afterbegin','<p>Native CSP lesson</p>');el.dispatchEvent(new Event('input',{bubbles:true}));});
  const savedResponse=await saved;assert.equal(savedResponse.status(),200);const source=savedResponse.request().postDataJSON().course;
  const result=await savedResponse.json();assert(result.contentid>0&&result.revision>0);evidence.saved={code:source.data.code,revision:result.revision};
  await page.locator('#preview-button').click();await page.locator('#preview-dialog').waitFor({state:'visible'});
  const preview=await page.locator('#preview-frame').contentFrame();await preview.locator('body').waitFor();
  assert.equal(await page.locator('#preview-frame').getAttribute('sandbox'),'allow-scripts');
  const frame=page.frames().find(f=>f!==page.mainFrame()&&f.url()==='about:srcdoc');assert(frame);
  await frame.locator('img').first().scrollIntoViewIfNeeded();
  const image=await frame.locator('img').first().evaluate(async im=>{await im.decode();return{width:im.naturalWidth,src:im.getAttribute('src')}});assert.equal(image.width,1,'Uploaded image decodes in isolated native preview');
  const fonts=await frame.evaluate(async()=>{await document.fonts.ready;return[...document.fonts].filter(f=>f.family.includes('RCFont')).map(f=>({family:f.family,status:f.status}))});assert(fonts.length>0&&fonts.every(f=>f.status==='loaded'));
  evidence.assets={image,fonts,resourceErrors};assert.deepEqual(resourceErrors,[]);
  assert.equal(await frame.evaluate(()=>{try{void parent.document;return 'allowed'}catch(e){return e.name;}}),'SecurityError');
  assert.equal(await evalDenied(frame),'EvalError','Preview policy still refuses eval');
  evidence.preview={parent_access:'denied',eval:'denied'};await page.locator('[data-close="preview-dialog"]').click();
  const fresh=await browser.newContext({viewport:{width:390,height:844}});await fresh.addCookies(cookies());const reloaded=await fresh.newPage();
  reloaded.on('pageerror',e=>errors.push({message:e.message,stack:e.stack}));await reloaded.goto(url);await reloaded.waitForFunction(()=>document.querySelector('.workspace')?.inert===false);
  await reloaded.locator('#outline-button').click();await reloaded.locator('#course-select').selectOption(source.data.code);await reloaded.locator('#outline-close').click();assert((await reloaded.locator('#editor-content').innerText()).includes('Native CSP lesson'),'Fresh browser must reload real server save');
  await reloaded.waitForFunction(()=>{const im=document.querySelector('#editor-content img');return im?.complete&&im.naturalWidth===1;});
  const home=await fresh.newPage();await home.goto(base+'/local/ustar/home.php');
  assert.equal(await home.evaluate(()=>Object.hasOwn(window.YUI_config||{},'global')),false,'Request-local bootstrap must not persist into another page');
  home.setDefaultTimeout(10000);
  home.on('pageerror', e => errors.push({message:e.message}));
  // The actual Harmony toolbar now exposes this accessible action, not the old plus label.
  const widgets=home.locator('.plus-bar').getByRole('button',{name:'Настроить виджеты',exact:true});
  await widgets.waitFor({state:'visible'});
  assert(await widgets.isEnabled(),'Native widget editor must be available');
  await widgets.click();
  const chooser=home.locator('dialog.plus-dialog[open]');
  await chooser.getByRole('heading',{name:'Настроить главную',exact:true}).waitFor();
  const removeFocus=chooser.getByRole('button',{name:'Убрать Фокус',exact:true});
  if(await removeFocus.count()) await removeFocus.click();
  await chooser.getByRole('button',{name:'＋ Фокус',exact:true}).click();
  await home.locator('[data-extra="focus"]').waitFor({state:'attached'});
  const hero=home.locator('[data-home-block="hero"]');
  const previousSpan=Number(await hero.getAttribute('data-span'));
  // Ensure a real change even if the native fixture already has half-width configured.
  const targetSpan=previousSpan===6?12:6;
  // The decorative CSS ::after chevron contributes to the button's accessible name.
  const heroChoice=chooser.locator('button.plus-name').filter({hasText:/^Приветствие$/});
  await heroChoice.waitFor({state:'visible'});
  assert.equal(await heroChoice.count(),1,'Expected exactly one greeting widget');
  await heroChoice.click();
  await chooser.getByRole('heading',{name:'Приветствие',exact:true}).waitFor();
  const savedLayout=home.waitForResponse(r=>{
    if(!r.url().includes('/home_layout.php')||r.request().method()!=='POST')return false;
    try {
      const layout=JSON.parse(new URLSearchParams(r.request().postData()||'').get('layout'));
      return layout.hero?.span===targetSpan;
    } catch {return false;}
  });
  await chooser.getByRole('button',{name:targetSpan===6?'½ ширины':'Весь ряд',exact:true}).click();
  const layoutResponse=await savedLayout;
  assert.equal(layoutResponse.status(),200);
  assert.equal((await layoutResponse.json()).ok,true,'Native server must accept the requested hero span');
  await home.waitForFunction(()=>document.querySelector('[data-home-status]')?.textContent==='Ваш вид главной сохранён');
  await chooser.getByRole('button',{name:'Готово',exact:true}).click();
  await home.setViewportSize({width:1440,height:940});
  await home.reload();
  await home.locator('[data-extra="focus"]').waitFor();
  await home.waitForFunction(span=>document.querySelector('[data-home-block="hero"]')?.dataset.span===span,String(targetSpan));
  assert.equal(await hero.getAttribute('data-span'),String(targetSpan),'Native hero width persists after reload');
  await widgets.click();
  await removeFocus.click();
  await home.locator('[data-extra="focus"]').waitFor({state:'detached'});
  await chooser.getByRole('button',{name:'Готово',exact:true}).click();
  await home.reload();
  await widgets.waitFor();
  assert.equal(await home.locator('[data-extra="focus"]').count(),0);
  evidence.harmonyWidgets='PASS';
  const intro=await fresh.newPage();
  intro.setDefaultTimeout(12000);
  await intro.setViewportSize({width:390,height:844});
  const local=base+'/local/ustar/';
  await intro.goto(local+'guide.php');
  const card=intro.locator('[data-ustar-intro]');
  await card.waitFor();
  await intro.waitForFunction(()=>document.querySelector('[data-ustar-intro] img')?.naturalWidth>0);
  await intro.goto(local+'guide.php?slide=6');
  for(let slide=1;slide<=6;slide++){
    await card.waitFor();
    assert.equal(await card.locator('progress').getAttribute('value'),String(slide));
    if(slide<6){
      await Promise.all([intro.waitForURL('**/guide.php?slide='+(slide+1)),
        card.locator('form').evaluate(form=>form.requestSubmit())]);
    }
  }
  await card.locator('input[value="accepted"]').check({force:true});
  await Promise.all([intro.waitForURL('**/guide.php'),card.locator('form').evaluate(form=>form.requestSubmit())]);
  await intro.goto(local+'contributions.php');
  await intro.locator('a[href*="state=pending"]').first().waitFor();
  await intro.goto(local+'executive.php');
  const report=intro.locator('table[data-report="departments"]');
  await report.waitFor();
  const view=intro.locator('select[aria-label="Вид отчёта"]').first();
  for(const index of [1,2,0]){
    await view.selectOption({index});
    assert.equal(await report.isVisible(),index===0);
  }
  const [csv]=await Promise.all([intro.waitForEvent('download'),
    intro.getByRole('button',{name:'Скачать CSV',exact:true}).first().click()]);
  assert.equal(csv.suggestedFilename(),'departments.csv');
  assert(fs.readFileSync(await csv.path(),'utf8').includes('Доля компании'));
  const breakdown=intro.locator('#breakdown');
  await breakdown.locator('.u-insights-ring').waitFor();
  const modes=await breakdown.locator('[name=detail] option').evaluateAll(nodes=>nodes.map(node=>node.value));
  for (const mode of ['people','skills','route','quiz','scorm','forms','library']) {
    assert.ok(modes.includes(mode),mode);
    await intro.goto(local+'executive.php?detail='+mode);
    assert.equal(await breakdown.locator('[name=detail]').inputValue(),mode);
    const [download]=await Promise.all([intro.waitForEvent('download'),breakdown.locator('a[href*="exportdetail"]').click()]);
    assert.equal(download.suggestedFilename(),'ustar-'+mode+'.csv');
    assert.ok(fs.readFileSync(await download.path(),'utf8').includes('Подразделение;Сотрудник'));
  }
  await intro.goto(local+'executive.php?division=d_must_not_exist');
  assert.equal(await breakdown.locator('tbody tr').count(),0);
  evidence.guideAndReports='PASS';
  await intro.goto(local+'forms.php?new=1');
  await intro.locator('input[name=title]').fill('План отдела');
  await intro.locator('#addquestion').click();
  assert.equal(await intro.locator('#questions fieldset').count(),2);
  await intro.locator('#questions [data-remove]').first().click();
  await intro.locator('#questions input[type=checkbox]').check();
  await intro.locator('#questions input[aria-label]').fill('Что планируете?');
  await intro.locator('button[value=save]').click();
  await intro.locator('#findperson').waitFor();
  assert.equal(await intro.locator('#questions input[aria-label]').inputValue(),'Что планируете?');
  evidence.formDraft='PASS';
  await intro.goto(local+'tasks.php?view=calendar');
  await intro.locator('.hc-week').waitFor();
  assert.equal(await intro.locator('.hc-week .hc-col').count(),7);
  await intro.locator('.hc-switch a').filter({hasText:'Задачи'}).click();
  await intro.locator('.hc-switch [aria-current=true]').filter({hasText:'Задачи'}).waitFor();
  assert.equal(await intro.locator('.hc-week .hc-card:not(.hc-task)').count(),0);
  await intro.locator('.hc-switch a').filter({hasText:'Все'}).click();
  await intro.locator('.hc-week').waitFor();
  assert.equal(await intro.evaluate(()=>document.documentElement.dataset.ustarDesign),'04');
  await intro.locator('[data-agenda]').click();
  assert(await intro.locator('[data-hc-list]').isVisible());
  await intro.locator('[data-agenda]').click();
  await intro.setViewportSize({width:1440,height:940});
  await intro.goto(local+'tasks.php?view=calendar&calview=month&focusdate=2026-12-01');
  assert.equal(await intro.locator('.hc-month .hc-col').count(),31);
  await intro.goto(local+'tasks.php?view=meetings&meetingsection=edit');
  await intro.locator('.hc-close').click();
  await intro.locator('.hc-week').waitFor();
  evidence.harmonyCalendar='PASS';
  assert.deepEqual(errors,[]);evidence.errors=errors;evidence.status='PASS';
  fs.writeFileSync(art+'/studio-native-browser.json',JSON.stringify(evidence,null,2));
  console.log('STUDIO_NATIVE_BROWSER=PASS actual Moodle/YUI/API, strict CSP, isolated preview, save/fresh reload');
 }finally{evidence.errors=errors;fs.writeFileSync(art+'/studio-native-browser.json',JSON.stringify(evidence,null,2));await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
