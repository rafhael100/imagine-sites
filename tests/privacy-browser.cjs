// Offline. Run from the repository root with Playwright and PHP 8.3+.
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright');
const {createHash} = require('node:crypto');
(async()=>{
  const browser = await chromium.launch({executablePath:process.env.CHROMIUM || undefined});
  try {
    for (const type of ['onepage','landing_page']) {
      const html=execFileSync(process.env.PHP || 'php',['-r',String.raw`
        use Imagine\Sites\Production\{StaticSiteRenderer,SiteBrief,PrivacyNotice};
        foreach (['StaticSiteRenderer','SiteBrief','PrivacyNotice','ReleaseArtifact'] as $file)
            require "src/Production/$file.php";
        echo (new StaticSiteRenderer())->render(new SiteBrief($argv[1],'Loja Exemplo','Coleção de verão',
          'Produção local','Saiba mais',['Conheça a coleção'],
          new PrivacyNotice('Loja Exemplo','dados@loja.example.test')))->html;
      `,type]);
      for (const width of [360,1366]) {
        const page = await browser.newPage({viewport:{width,height:800}});
        const extra=[];
        await page.route('**/*', route=>{
          if (route.request().url()==='https://loja.example.test/') return route.fulfill({body:html,contentType:'text/html;charset=utf-8'});
          extra.push(route.request().url());
          return route.abort();
        });
        await page.goto('https://loja.example.test/');
        for (const id of ['privacidade','preferencias']) {
          await page.locator('footer a[href="#'+id+'"]').click({timeout:3000});
          assert.equal(new URL(page.url()).hash,'#'+id);
          assert.equal(await page.locator('#'+id).count(),1);
          assert(await page.locator('#'+id).isVisible());
        }
        assert((await page.locator('footer').innerText()).includes('dados@loja.example.test'));
        assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth && !localStorage.length && !document.cookie));
        assert.deepEqual(extra,[]);
        console.log(type,width,createHash('sha256').update(html).digest('hex'));
        await page.close();
      }
    }
  } finally { await browser.close(); }
})().catch(err=>{console.error(err);process.exitCode=1});
