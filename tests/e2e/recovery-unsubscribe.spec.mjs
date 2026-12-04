import {test, expect} from '@playwright/test';
import {readFileSync} from 'node:fs';
import {join} from 'node:path';

const origin = process.env.BRVTAL_UNSUB_BROWSER_URL;
const path = '/api/ticketing/recovery-unsubscribe.php';
if (!origin) {
  test('2457 source contract: explicit confirmation, no stored bearer', () => {
    const view = readFileSync('config/recovery_unsubscribe_view.php','utf8');
    expect(view.includes('history.replaceState(null')).toBe(true);
    expect(view.includes("credentials:'omit'")).toBe(true);
    expect(view.includes("button.addEventListener('click'")).toBe(true);
    expect(/localStorage|sessionStorage|document\.cookie|<script src=/.test(view)).toBe(false);
  });
} else {
  test.use({trace:'off',screenshot:'off'});
  for (const width of [390,1440]) {
    test('2457 real confirmation at '+width+'px', async ({page, context}) => {
      const token = process.env.BRVTAL_UNSUB_BROWSER_TOKEN;
      const dir = process.env.BRVTAL_UNSUB_CAPTURE_DIR;
      expect(/^http:\/\/127\.0\.0\.1:\d+$/.test(origin)).toBe(true);
      expect(/^ru1\.[A-Za-z0-9_-]{104}$/.test(token)).toBe(true);
      await page.setViewportSize({width,height:844});
      let posts = 0;
      let safe = true;
      let expectedToken = token;
      await page.route('**/*', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== origin) { safe = false; return route.abort(); }
        if (url.href.includes(token)) safe = false;
        if (request.method() === 'POST') {
          posts++;
          const body = request.postDataJSON();
          const headers = await request.allHeaders();
          safe = safe && url.pathname === path && body.action === 'unsubscribe'
            && body.affirmative === true && body.token === expectedToken
            && Object.keys(body).sort().join(',') === 'action,affirmative,token'
            && !headers.cookie && !headers.referer && headers.origin === origin;
        }
        return route.continue();
      });
      await page.goto(origin+'/api/ticketing/recovery-unsubscribe-baseline.php');
      await expect(page.locator('body')).toContainText('confirmation_required');
      await page.screenshot({path:join(dir,'before-'+width+'.png')});
      await page.goto(origin+path+'#'+token);
      const confirm = page.getByRole('button',{name:'Confirmar baja'});
      await expect(confirm).toBeEnabled();
      expect(new URL(page.url()).hash === '').toBe(true);
      expect(posts).toBe(0);
      expect(await page.evaluate(()=>localStorage.length===0 && sessionStorage.length===0)).toBe(true);
      expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
      await page.screenshot({path:join(dir,'after-'+width+'.png')});
      await page.keyboard.press('Tab');
      await expect(confirm).toBeFocused();
      await page.keyboard.press('Enter');
      await expect(page.getByRole('status')).toContainText('Baja confirmada');
      await expect(confirm).toBeDisabled();
      expect(posts).toBe(1);
      await page.screenshot({path:join(dir,'success-'+width+'.png')});
      await page.reload();
      await expect(confirm).toBeDisabled();
      const invalid = token.slice(0,40)+(token[40]==='A'?'B':'A')+token.slice(41);
      // A fragment-only navigation on the same document cannot initialize a new capability.
      await page.goto(origin+'/api/ticketing/recovery-unsubscribe-baseline.php');
      expectedToken = invalid;
      await page.goto(origin+path+'#'+invalid);
      await expect(confirm).toBeEnabled();
      await confirm.click();
      await expect(page.getByRole('status')).toContainText('No se pudo confirmar');
      expect(posts).toBe(2);
      await page.screenshot({path:join(dir,'error-'+width+'.png')});
      expect((await context.cookies()).length).toBe(0);
      expect(safe).toBe(true);
    });
  }
}
