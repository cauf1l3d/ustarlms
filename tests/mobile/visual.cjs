// Real USTAR templates and all theme partials, synthetic data, desktop/mobile Chromium.
const fs = require('fs'), path = require('path'), http = require('http'), assert = require('assert');
const sass = require('sass'), Mustache = require('mustache'), {chromium} = require('playwright');
const repo = path.resolve(__dirname, '../..'), out = path.join(repo, 'artifacts/mobile');
fs.mkdirSync(out, {recursive:true});
const lib = fs.readFileSync(path.join(repo,'moodle/theme/ustar/lib.php'),'utf8');
const styles = [...lib.matchAll(/__DIR__ \. '\/scss\/([^']+)'/g)].map(m => fs.readFileSync(path.join(repo,'moodle/theme/ustar/scss',m[1]),'utf8')).join('\n');
const css = sass.compileString(styles, {logger:sass.Logger.silent}).css;
fs.writeFileSync(path.join(out,'theme.css'),css);
const template = name => fs.readFileSync(path.join(repo, 'moodle', name),'utf8');
const navigationLabels=['Главная','Обучение','Задачи','Команда','Сообщения','Каталог','Контроль','Настройки'];
let origin;
const files = '/theme/ustar/pix/brand/';
const nativeLogin = `<div class="login-container"><div class="loginform"><form class="login-form"><input type="hidden" name="logintoken" value="fixture"><div class="login-form-username"><label class="visually-hidden" for="username">Логин</label><input class="form-control" id="username" name="username" placeholder="Логин" autocomplete="username"></div><div class="login-form-password"><label class="visually-hidden" for="password">Пароль</label><div class="toggle-sensitive-wrapper"><input id="password" name="password" placeholder="Пароль" type="password" autocomplete="current-password"><button type="button" class="toggle-sensitive-btn" aria-label="Показать пароль">◉</button></div></div><div class="login-form-submit"><button type="submit" class="btn btn-primary">Вход →</button></div></form><div class="login-form-forgotpassword"><a href="#reset">Забыли пароль?</a></div><div class="login-divider"></div><h2 class="login-heading">Некоторые курсы доступны для гостей</h2><form id="guestlogin"><button class="btn btn-secondary" id="loginguestbtn">Зайти гостем</button></form><div class="login-divider"></div><div class="d-flex"><button class="btn btn-secondary">Русский (ru)</button><button class="btn btn-secondary">Используем файлы cookie</button></div></div></div>`;
function headContent() { return `<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>*,*::before,*::after{box-sizing:border-box}body{margin:0;font:16px/1.5 system-ui,sans-serif}button,input,textarea,select{font:inherit}a{color:inherit}label{display:block}.visually-hidden{position:absolute;width:1px;height:1px;padding:0;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}.btn{display:inline-block;text-align:center;cursor:pointer}</style><link rel="stylesheet" href="/theme.css"><script defer src="/local/ustar/app.js"></script>`; }
function head() { return `<!doctype html><html lang="ru"><head>${headContent()}</head>`; }
function render(page, theme) {
  const partials={
    'local_ustar/chat_composer':template('local/ustar/templates/chat_composer.mustache'),
    'local_ustar/chat_inbox':template('local/ustar/templates/chat_inbox.mustache'),
    'local_ustar/chat_search':template('local/ustar/templates/chat_search.mustache'),
    'theme_boost/head':head(),'core/local/toast/wrapper':'','theme_boost/footer':'','local_ustar/messages_thread':template('local/ustar/templates/messages_thread.mustache'),'local_ustar/adaptation_reset':template('local/ustar/templates/adaptation_reset.mustache')};
  if(page==='login'||page==='login-error'||page==='registration') {
    const register = `<div class="u-register"><h2>Регистрация в Академии</h2><p>Заявка будет направлена HRD.</p><form><div class="u-register-names"><label>Имя<input></label><label>Фамилия<input></label></div><label>Логин<input></label><label>Email<input type="email"></label><label>Пароль<input type="password"></label><label>Подразделение<select><option>Выберите подразделение</option></select></label><button class="btn btn-primary">Создать профиль</button></form></div>`;
    return Mustache.render(template('theme/ustar/templates/login.mustache'), {bodyattributes:'class="pagelayout-login ustar-auth-body"',starttitle:page==='registration'?'Создай профиль':'Начни с входа',loginreferenceurl:files+'login-reference-20260914.png',loginbackgroundurl:files+'login-background-20261002.webp',loginurl:'/login',signupurl:'/registration',signupenabled:page!=='registration',output:{main_content:page==='registration'?register:(page==='login-error'?'<div class="alert">Неверный логин или пароль</div>':'')+nativeLogin}},partials);
  }
  const nav = navigationLabels.map((label,i)=>({label,short:label,url:'/home',icon:'<span aria-hidden="true">○</span>',active:i===0}));
  let content;
  if(page==='messages'||page==='messages-list'||page==='messages-disabled') {
    const current={id:10,title:'Рабочая команда магазина',isgroup:true,membercount:3,canmanage:true,members:[{id:11,fullname:'Сотрудник Один',removable:true}],cansend:true,hasmessages:true,messages:[{id:1,sender:'Сотрудник Один',text:'Обсудим обучение и рабочие вопросы.',time:'01.10 12:00'},{id:2,mine:true,sender:'Вы',text:'Медиа и документы в переписке',time:'01.10 12:01',attachments:[{name:'Фото.png',size:'24 КБ',image:true,url:files+'ustar-app-icon.png',downloadurl:files+'ustar-app-icon.png'}]}]};
    content='<style>'+template('local/ustar/styles/workchat.css')+'</style>'+Mustache.render(template('local/ustar/templates/messages.mustache'),{available:page!=='messages-disabled',cancreate:true,hascurrent:page==='messages',current:page==='messages'?current:null,conversationid:page==='messages'?10:0,sesskey:'fixture',requestid:'fixture_request_000000000',apiurl:'/api',listurl:'/messages-list',maxbytes:25000000,maxsize:'25 МБ',maxpostbytes:50000000,hasconversations:true,conversations:[{id:10,title:'Рабочая команда магазина',url:'/messages',preview:'Медиа и документы',hasunread:true,unread:2},{id:11,title:'Коллега',preview:'Последнее сообщение',url:'/messages'}]},partials);
  } else if(page==='adaptation-control') {
    const current={id:1,employee:'Сотрудник Тестовый',manager:'Руководитель Тестовый',position:'Продавец-кассир',statuslabel:'Активна',canreset:true,plannedworkdays:10,paireddays:0,detailurl:'/adaptation-control'};
    const cycles=[current,{...current,id:2,canreset:false,statuslabel:'Завершена'},{...current,id:3,canreset:false,statuslabel:'Назначение отменено'}];
    content='<style>'+template('local/ustar/styles/adaptation_control.css')+'</style>'+Mustache.render(template('local/ustar/templates/adaptation_control.mustache'),{operationsurl:'/team',controlurl:'/capture-reset',sesskey:'fixture',activecount:1,opencount:0,incontrolcount:0,criticalcount:0,hascycles:true,cycles,hasdetail:true,detail:current},partials);
  } else if(page==='achievements') {
    const rows=[{displayname:'Сотрудник Один',initials:'СО',avatarurl:files+'mascot-round.png',current:true,rank:1,points:600,medal:'🥇'},
      {displayname:'Сотрудница Без Фото',initials:'СБ',current:false,rank:2,points:0,medal:'🥈'}];
    content=Mustache.render(template('local/ustar/templates/achievements.mustache'),{hascompetition:true,competitiontitle:'Учебный сезон',competitionprivacy:'Рейтинг участников сезона',competitionruleversion:1,competitionenddate:'10.10.2026',top:rows,hastop:true,rankrows:rows,hasrankrows:true},partials);
  } else {
    content='<div class="u-product-page"><header class="u-product-head"><div><h1>Моя команда</h1><p>Сводка и рабочие действия</p></div><button class="u-btn">Создать задачу</button></header><table class="generaltable"><tr><th>Сотрудник</th><th>Подразделение</th><th>Текущий маршрут</th></tr><tr><td>Синтетический сотрудник</td><td>Торговый зал</td><td>Обучение и аттестация</td></tr></table></div>';
  }
  const html=Mustache.render(template('theme/ustar/templates/shell.mustache'),{bodyattributes:`class="u-shell-page ${page.startsWith('messages')?'u-personal-wide u-messenger-page':'u-standard-width'}"`,navitems:nav,mobilenavitems:nav.slice(0,4),preset:'yellow',productname:'Академия',initials:'СА',messagesurl:'/local/ustar/messages.php',notificationsurl:'/local/ustar/notifications.php',profilesettingsurl:'/local/ustar/profile_settings.php',guideurl:'/home',logouturl:'/login/logout.php',output:{doctype:'<!doctype html>',htmlattributes:'lang="ru"',standard_head_html:headContent(),main_content:content,standard_end_of_body_html:page.startsWith('messages')?'<script src="/local/ustar/messages.js"></script>':''}},partials);
  return html.replace('<body ','<body data-theme="'+theme+'" ');
}
const server=http.createServer((req,res)=>{
  const url=new URL(req.url,'http://localhost'), p=url.pathname;
  if(p==='/theme.css'){res.setHeader('Content-Type','text/css');return res.end(css);}
  if(['/login','/login-error','/registration','/messages','/messages-list','/messages-disabled','/team','/achievements','/adaptation-control'].includes(p)){res.setHeader('Content-Type','text/html');return res.end(render(p.slice(1),url.searchParams.get('theme')||'light'));}
  if(p==='/api'){res.setHeader('Content-Type','application/json');return res.end(JSON.stringify({ok:true,html:'',signature:'fixture',cansend:true}));}
  const file=path.join(repo,'moodle',p);
  if(file.startsWith(path.join(repo,'moodle')+'/')&&fs.existsSync(file)&&fs.statSync(file).isFile()){res.setHeader('Content-Type',file.endsWith('.js')?'application/javascript':file.endsWith('.webp')?'image/webp':'image/png');return fs.createReadStream(file).pipe(res);}
  res.statusCode=404;res.end();
});
(async()=>{
  await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));origin='http://127.0.0.1:'+server.address().port;
  const extra=process.env.USTAR_CHROMIUM?{executablePath:process.env.USTAR_CHROMIUM}:{};
  const browser=await chromium.launch({...extra,headless:true,args:['--no-sandbox']});
  const evidence=[];
  try {
    for(const width of [320,390,768,1366,1920]) {
      for(const scenario of ['login','login-error','registration','messages','messages-list','messages-disabled','team','achievements','adaptation-control', ...([390,1366].includes(width)?['login?theme=dark','registration?theme=dark','messages?theme=dark','messages-list?theme=dark','team?theme=dark','achievements?theme=dark','adaptation-control?theme=dark']:[])]) {
        const name=scenario.split('?')[0],theme=scenario.includes('dark')?'dark':'light';
        const page=await browser.newPage({viewport:{width,height:844},hasTouch:width<1024,isMobile:width<1024}),errors=[];
        page.on('pageerror',e=>errors.push(e.message));
        if(theme==='dark') await page.addInitScript(()=>localStorage.setItem('ustar-theme','dark'));
        await page.goto(origin+'/'+scenario);await page.waitForTimeout(100);
        const sizes=await page.evaluate(()=>({width:innerWidth,scroll:document.documentElement.scrollWidth}));
        assert(sizes.scroll<=width+1,`${name} ${width} overflow ${sizes.scroll}`);
        assert.deepStrictEqual(errors,[],`${name} ${width} JS errors`);
        if(name==='messages-list'){
          const tabs=await page.locator('.u-chat-tabs > a').evaluateAll(nodes=>nodes.map(a=>{
            const label=a.querySelector('span')||a, b=a.getBoundingClientRect();
            return label.scrollWidth<=label.clientWidth+1 && b.width>0 &&
              document.elementFromPoint(b.x+b.width/2,b.y+b.height/2)?.closest('a')===a;
          }));
          assert.deepStrictEqual(tabs,[true,true,true], 'Chat tabs '+width);
        }
        if(name==='messages'){
          const box=await page.locator('[data-chat-compose]').boundingBox();
          assert(box && box.x>=0 && box.x+box.width<=width+1, 'Composer width');
          assert(box.y+box.height<=844+1, `Composer out of viewport ${width}: ${box.y+box.height}`);
        }
        if(name==='login'&&width>900){
          const a=await page.locator('.ustar-auth-brand').boundingBox(),b=await page.locator('.ustar-auth-auth').boundingBox();
          assert(Math.abs(a.width-b.width)<1,'Unequal login column widths');
          const art=await page.locator('.ustar-auth-artwork').boundingBox();
          assert(Math.abs(a.height-art.height)<1&&Math.abs(a.y-art.y)<1,'Empty bands around login artwork');
          assert(Math.abs(art.width/art.height-712/837)<0.002,'Artwork proportions changed');
          assert((await page.locator('body').evaluate(el=>getComputedStyle(el).backgroundImage)).includes('login-background-20261002.webp'),'Missing supplied login backdrop');
        }
        if(name==='adaptation-control') {
          assert.strictEqual(await page.locator('.u-adapt-reset').count(),2,'Reset must appear for the active cycle in registry and detail only');
          await page.locator('.u-adapt-reset summary').first().click();
          const form=page.locator('.u-adapt-reset form').first();
          assert(await form.isVisible(),'Reset form did not open');
          assert.strictEqual(await form.locator('input[name=adaptationid]').inputValue(),'1');
          await form.locator('textarea').fill('Ошибочное назначение адаптации');
          assert(await form.locator('textarea').evaluate(el=>getComputedStyle(el).color===getComputedStyle(el.closest('form')).color),'Reset reason must use readable theme text');
          assert.strictEqual(await form.evaluate(el=>el.checkValidity()),false,'Confirmation is required');
          await form.locator('input[name=confirmreset]').check();
          assert.strictEqual(await form.evaluate(el=>el.checkValidity()),true);
          assert((await page.evaluate(()=>document.documentElement.scrollWidth))<=width+1,'Expanded reset form overflows');
        }
        if(name==='achievements') {
          assert.strictEqual(await page.locator('.u-leaderboard-avatar img').count(),2);
          assert.strictEqual(await page.locator('.u-leaderboard-avatar span').count(),2);
          const picture=page.locator('.u-leaderboard-avatar img').first();
          // Lazy/async images do not block page load; wait for the actual asset.
          await picture.scrollIntoViewIfNeeded();
          await page.waitForFunction(el=>el.complete&&el.naturalWidth>0,
            await picture.elementHandle(),{timeout:5000});
          await picture.evaluate(el=>el.decode());
          assert(await picture.evaluate(el=>el.complete&&el.naturalWidth>0),`Broken profile picture ${width} ${theme}`);
          assert.strictEqual(await page.locator('.u-leaderboard-avatar').first().evaluate(el=>getComputedStyle(el,'::after').content),'none');
          assert.notStrictEqual(await page.locator('.u-leaderboard-avatar span').first().evaluate(el=>getComputedStyle(el.parentElement).fontSize),'0px');
        }
        if(name==='team'&&width<768){
          await page.locator('[data-mobile-menu-open]').click();
          const menu=page.locator('#u-mobile-menu');
          assert(await menu.isVisible(),'Mobile menu opens');
          const sections=menu.getByRole('navigation',{name:'Все разделы',exact:true});
          const expected=[
            ['Войти по QR','/local/ustar/harmonyquick.php?scan=1'],
            ['Безопасность','/local/ustar/harmonyquick.php?device=1'],
            ...navigationLabels.map(label=>[label,'/home'])
          ];
          const actual=await sections.locator('a').evaluateAll(nodes=>nodes.map(a=>[
            a.querySelector(':scope > span:not([aria-hidden="true"])')?.textContent.trim(),
            a.getAttribute('href')
          ]));
          assert.deepStrictEqual(actual,expected,'All fixture sections and the QR/security routes appear exactly once');
          for(const [label] of expected){
            const link=sections.getByRole('link',{name:label,exact:true});
            assert.equal(await link.count(),1,label+' accessible link');
            assert(await link.isVisible(),label+' visible in mobile menu');
          }
          assert.equal(await sections.locator('[aria-current="page"]').count(),1,'One current section');
          assert.equal(await sections.getByRole('link',{name:'Главная',exact:true}).getAttribute('aria-current'),'page');
          assert(await menu.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'Expanded mobile menu overflows');
          await page.locator('[data-mobile-menu-close]').click();
          assert(!await menu.isVisible(),'Mobile menu closes');
        }
        await page.screenshot({path:path.join(out,`${name}-${width}${theme==='dark'?'-dark':''}.png`),fullPage:true});
        evidence.push({name,width,theme,overflow:false,js_errors:errors});
        if(name==='messages'&&width===390&&theme==='light') {
          const input=page.locator('[data-chat-compose] textarea');
          await input.fill('Проверка черновика');
          for (const [w,h] of [[740,360],[768,360],[812,375],[844,390],[896,414],[932,430],[390,844]]) {
            await page.setViewportSize({width:w,height:h});
            await page.waitForFunction(()=> {
              const send=document.querySelector('.u-chat-send').getBoundingClientRect();
              return send.bottom<=innerHeight && send.top>=0 && send.width>0
                && document.elementFromPoint(send.x+send.width/2,send.y+send.height/2)?.closest('.u-chat-send');
            },null,{timeout:3000});
            assert((await input.boundingBox()).width>=140,'Narrow composer '+w);
            assert.equal(await input.inputValue(),'Проверка черновика');
          }
          await input.focus();
          // Model the visual viewport shrinking while the layout viewport stays tall.
          await page.evaluate(()=>{
            Object.defineProperty(window,'visualViewport',{configurable:true,value:{height:390,width:390,offsetTop:0,offsetLeft:0,scale:1,addEventListener(){}}});
            window.dispatchEvent(new Event('resize'));
          });
          await page.waitForTimeout(100);
          const compose=await page.locator('[data-chat-compose]').boundingBox();
          assert(compose.y+compose.height<=390,'Keyboard covers the send controls');
          assert(await page.locator('body.u-chat-keyboard').count()===1);
          await page.screenshot({path:path.join(out,'messages-390-keyboard.png'),fullPage:true});
          evidence.push({name:'messages-keyboard',width,theme,visual_height:390,composer_visible:true});
        }
        await page.close();
      }
    }
    // Exercise the real AMD shell against isolated fixtures. No account preferences leave localhost.
    for (const theme of ['light', 'dark']) {
      const page = await browser.newPage({viewport:{width:390,height:844},hasTouch:true});
      const errors = [];
      page.on('pageerror', e => errors.push(e.message));
      await page.addInitScript(value => localStorage.setItem('ustar-theme',value),theme);
      await page.goto(origin+'/team');
      await page.evaluate(() => {
        document.querySelector('#u-search-panel').dataset.api = '/find';
        document.querySelector('#u-preset-panel').dataset.prefUrl = '/palette';
        window.define = (_, factory) => factory().init();
      });
      await page.addScriptTag({path:path.join(repo,'moodle/theme/ustar/amd/build/shell.min.js')});
      await page.route('**/find?*', route => route.fulfill({json:{ok:true,groups:[{label:'Курсы',
        items:Array.from({length:14},(_,i)=>({label:i+' '+ 'Товароведение'.repeat(5),meta:'Программа развития',url:'#'}))}]}}));
      await page.route('**/palette', route => route.fulfill({json:{ok:true,
        preset:new URLSearchParams(route.request().postData()).get('preset')}}));
      const panel = page.locator('#u-preset-panel');
      await page.tap('[data-mobile-menu-open]');
      for (const width of [320,380,381,390]) {
        await page.setViewportSize({width,height:844});
        assert.equal(await page.locator('.u-menu-notifications').isVisible(),width<=380);
        assert.equal(await page.locator('.u-topbar a[href*="notifications.php"]').isVisible(),width>380);
      }
      await page.tap('[data-mobile-preset]');
      await panel.waitFor();
      await page.evaluate(()=>new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r))));
      assert(await panel.evaluate(e=>e.contains(document.activeElement)),'Focus lost on dialog close');
      await page.keyboard.press('Escape');
      assert(await page.locator('[data-mobile-menu-open]').evaluate(e=>e===document.activeElement));
      await page.setViewportSize({width:1024,height:390});
      const presets = await panel.locator('[data-u-preset]').evaluateAll(nodes=>nodes.map(n=>n.dataset.uPreset));
      assert.equal(presets.length,12);
      for (const preset of presets) {
        await page.click('#u-preset-trigger .u-navitem__label');
        await panel.waitFor();
        const rect = await panel.boundingBox();
        assert(rect.y>=0 && rect.y+rect.height<=390);
        await panel.locator('[data-u-preset="'+preset+'"]').click();
        await panel.waitFor({state:'hidden'});
        assert.equal(await page.locator('html').getAttribute('data-ustar-preset'),preset);
      }
      for (const [width,height] of [[320,568],[568,320],[390,844],[820,1180],[1366,768]]) {
        await page.setViewportSize({width,height});
        await page.click('#u-search-trigger');
        await page.fill('#u-global-search-input','тов'+width);
        const results=page.locator('#u-global-search-results');
        const last=results.locator('a').last();
        await last.waitFor();
        await page.keyboard.press('Shift+Tab');
        assert(await last.evaluate(e=>e===document.activeElement));
        await page.keyboard.press('Tab');
        assert.equal(await page.evaluate(()=>document.activeElement.id),'u-global-search-input');
        assert(await results.evaluate(e=>e.scrollWidth<=e.clientWidth+1 &&
          e.getBoundingClientRect().bottom<=e.parentElement.getBoundingClientRect().bottom));
        await page.keyboard.press('Escape');
        assert(await page.locator('#u-search-panel').isHidden());
      }
      assert.deepStrictEqual(errors,[]);
      evidence.push({name:'shell',theme,presets:presets.length,searchSizes:5});
      await page.close();
    }
    fs.writeFileSync(path.join(out,'results.json'),JSON.stringify(evidence,null,2));
    console.log('MOBILE_TEMPLATE_CHROMIUM=PASS scenarios='+evidence.length);
  } finally {await browser.close();server.close();}
})().catch(e=>{console.error(e);server.close();process.exitCode=1;});
