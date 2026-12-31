const { chromium } = require('playwright');
const assert = require('node:assert/strict');
(async () => {
  const browser = await chromium.launch({headless:true});
  // Run from the repository root with a local static server on port 8765.
  // API and external resources are mocked: no staging/production data is used.
  const base = 'http://127.0.0.1:8765';
  const cases = [
    ['/index.html',1366,false], ['/directory.html',1366,false], ['/activity/bradworthy-baby-and-toddler-group',1366,false],
    ['/auth.html?next=%2Fmy-hub.html',1366,false], ['/auth.html?next=%2Fmy-hub.html',390,false],
    ['/index.html',1200,false], ['/directory.html',1280,true], ['/index.html',1024,false], ['/directory.html',768,false],
    ['/activity/bradworthy-baby-and-toddler-group',390,false], ['/index.html',320,false], ['/directory.html',320,true],
    ['/directory.html',390,true], ['/index.html',1920,false]
  ];
  for (const [path,width,auth] of cases) {
    const page = await browser.newPage({viewport:{width,height:900}});
    await page.route('**/*', async route => {
      const url = new URL(route.request().url());
      if (url.origin !== base) return route.abort();
      if(url.pathname.startsWith('/activity/')) return route.fulfill({path:process.cwd()+'/activity.html',contentType:'text/html'});
      if(url.pathname === '/api/auth.php') return route.fulfill({json:auth?{ok:true,authenticated:true,user:{first_name:'Alexandralongfirstname',role:'family'},csrf:'test'}:{ok:true,authenticated:false}});
      if(url.pathname.startsWith('/api/')) return route.fulfill({json:{ok:true,data:[],pagination:{pages:1}}});
      return route.continue();
    });
    await page.goto(base+path,{waitUntil:'domcontentloaded'});
    const header = page.locator('header.bh-site-header');
    await header.waitFor();
    await page.waitForFunction(()=>document.querySelector('link[data-bh-header-style]')?.sheet);
    if(auth) await header.locator('.bh-header-signout').waitFor();
    const actual = await header.evaluate(h => {
      const q=s=>h.querySelector(s), b=e=>{let r=e.getBoundingClientRect();return {left:r.left,right:r.right,top:r.top,bottom:r.bottom,width:r.width,height:r.height}};
      const logo=q('.bh-header-wordmark'), nav=q('.bh-main-nav'), controls=q('.bh-header-actions'), search=q('.bh-header-search-toggle'), signin=q('.bh-sign-in-btn'),menu=q('.bh-mobile-menu');
      return {gap:getComputedStyle(h).marginBlockEnd, nextMain:document.querySelector('main')?.getBoundingClientRect().top, heroTop:document.querySelector('.auth-hero')?.getBoundingClientRect().top, header:b(h), viewport:document.documentElement.clientWidth, logo:b(logo), nav:b(nav), controls:b(controls), search:b(search), signIn:b(signin),menu:b(menu), font:getComputedStyle(logo).fontFamily, background:getComputedStyle(h).backgroundColor, text:logo.textContent, links:[...nav.querySelectorAll('a')].map(e=>({text:e.textContent,box:b(e)})), hasImage:!!q('.bh-header-logo img'), home:q('.bh-header-logo').getAttribute('href')};
    });
    assert.equal(actual.text,'Bubba Hub');
    assert.match(actual.font,/Raleway/i);
    assert.equal(actual.hasImage,false);
    assert.equal(actual.home,base+'/index.html');
    assert.equal(actual.background,'rgb(228, 238, 229)');
    assert.ok(actual.logo.width>0 && actual.logo.height>0);
    if (path.startsWith('/auth.html')) {
      assert.ok(parseFloat(actual.gap)>=8 && parseFloat(actual.gap)<=15, 'auth header spacing: '+actual.gap);
      assert.ok(actual.heroTop-actual.header.bottom>=7.5, 'sign-in banner must not touch the header');
    }
    if (path==='/index.html') assert.equal(actual.gap,'0px','preserve existing homepage hero spacing');
    assert.ok(Math.abs(actual.header.left)<1 && Math.abs(actual.header.right-actual.viewport)<1,JSON.stringify(actual));
    assert.ok(actual.logo.left>=0 && actual.logo.right<=actual.viewport,JSON.stringify(actual));
    assert.ok(actual.controls.right<=actual.viewport+1,JSON.stringify(actual));
    assert.ok(actual.signIn.width>0 && actual.signIn.right<=actual.viewport+1,JSON.stringify(actual));
    assert.ok(actual.logo.right<=actual.controls.left+1 || actual.logo.bottom<=actual.controls.top+1,'wordmark and controls must not overlap');
    assert.ok(actual.search.right<=actual.viewport+1,JSON.stringify(actual));
    // The sign-in route can auto-open its existing modal, which intentionally
    // intercepts background clicks. Verify header geometry here; exercise the
    // same menu and search controls on the other public routes below.
    if (path.startsWith('/auth.html')) {
      assert.ok(width<=1199 ? actual.menu.width>0 : actual.links.every(l=>l.box.width>0));
      console.log('PASS auth banner gap',width,actual.gap,'actual hero gap',actual.heroTop-actual.header.bottom);
      await page.close();
      continue;
    }
    if (width<=1199) {
      assert.ok(actual.menu.width>0);
      assert.equal(actual.nav.width,0);
      await header.locator('.bh-mobile-menu').click();
      const links = header.locator('.bh-main-nav a');
      assert.equal(await links.count(),8);
      for (const link of await links.all()) assert.ok(await link.isVisible());
      await page.keyboard.press('Escape');
      assert.equal(await header.locator('.bh-mobile-menu').getAttribute('aria-expanded'),'false');
      await header.locator('.bh-mobile-menu').click();
      await header.locator('.bh-header-search-toggle').click();
      assert.equal(await header.locator('.bh-mobile-menu').getAttribute('aria-expanded'),'false');
    } else {
      assert.equal(actual.menu.width,0);
      assert.ok(actual.links.every(l=>l.box.width>0&&l.box.right<=actual.viewport+1));
      if (width >= 1366 && !auth) assert.equal(new Set(actual.links.map(l=>l.box.top)).size,1,'desktop menu should be a single row');
      assert.ok(actual.logo.right<=actual.nav.left+1);
      await header.locator('.bh-header-search-toggle').click();
    }
    assert.equal(await header.locator('.bh-header-search-toggle').getAttribute('aria-expanded'),'true');
    assert.ok(await header.locator('.bh-header-search-bar').isVisible());
    const searchRect=await header.locator('.bh-header-search-bar').boundingBox();
    assert.ok(searchRect.x>=0 && searchRect.x+searchRect.width<=actual.viewport+1);
    assert.ok(await header.locator('[name=keyword]').isVisible());
    await header.locator('.bh-header-search-toggle').click();
    console.log('PASS',path,width,'auth='+auth,'header='+actual.header.width,'logo='+actual.logo.width.toFixed(1));
    await page.close();
  }
  // Force a shared fragment fetch failure, leaving a static text fallback.
  const page=await browser.newPage({viewport:{width:1366,height:900}});
  await page.route('**/*', route=>{
    const url=new URL(route.request().url());
    if(url.origin!==base || url.pathname==='/components/header.html')return route.abort();
    if(url.pathname.startsWith('/api/'))return route.fulfill({json:{ok:true,data:[],pagination:{pages:1}}});
    return route.continue();
  });
  await page.goto(base+'/directory.html',{waitUntil:'domcontentloaded'});
  await page.waitForFunction(()=>document.querySelector('link[data-bh-header-style]')?.sheet);
  assert.equal(await page.locator('.site-header .bh-header-wordmark').textContent(),'Bubba Hub');
  assert.equal(await page.locator('.site-header .brand img').count(),0);
  console.log('PASS directory fallback on shared header request failure');
  await browser.close();
})().catch(e=>{console.error(e);process.exit(1)});
