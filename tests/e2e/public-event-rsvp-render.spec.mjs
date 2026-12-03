import {test,expect} from '@playwright/test';
import {execFileSync} from 'node:child_process';
import {readFileSync,mkdirSync} from 'node:fs';
import {resolve} from 'node:path';

const origin='http://127.0.0.1:4173', path='/events/rsvp-fixture', id='a'.repeat(32);
const php=`require_once 'config/public_seo.php'; require_once 'config/public_page.php';
    $state=$argv[1]; $spec=json_decode($argv[2],true,flags:JSON_THROW_ON_ERROR);
    $form=['title'=>$spec['title'],'fields'=>array_map(static fn($f)=>['label'=>$f['label']],$spec['fields']),'submit'=>$spec];
    $rsvp=$state==='none'?null:($state==='active'?['state'=>'active','form'=>$form]:['state'=>$state]);
    $page=['entity'=>['id'=>1,'route_type'=>'events','slug'=>'rsvp-fixture','title'=>'Evento sintético',
        'description'=>'Confirmación de asistencia al evento.','status'=>'published'],'facts'=>['LOCATION'=>'Pereira / Colombia'],
        'links'=>[],'related'=>[],'record'=>['state'=>'active'],'rsvp'=>$rsvp,'degraded'=>false];
    $seo=['title'=>'Evento sintético','description'=>'Confirmación de asistencia al evento.','image'=>'',
        'canonical'=>'https://www.brvtal.com.co/events/rsvp-fixture','schema'=>[]];
    echo brvtal_public_entity_page($page,$seo);`;
const spec={id,version:1,event_id:1,title:'Confirmar asistencia',notice:'Aviso sintético de privacidad',fields:[
    {id:'name',label:'Nombre',type:'text',required:true,max_length:100},
    {id:'consent_ok',label:'Acepto el aviso de privacidad',type:'consent',required:true,purpose:'privacy',notice_version:'fixture-v1'}
]};
async function mount(page,root,state,calls){
    const html=execFileSync('php',['-r',php,state,JSON.stringify(spec)],{cwd:root,encoding:'utf8'});
    await page.route('**/*',async route=>{
        const req=route.request(),u=new URL(req.url());
        if(u.origin!==origin)return route.abort();
        if(u.pathname===path)return route.fulfill({contentType:'text/html',body:html});
        if(u.pathname==='/api/forms.php'){
            expect(u.searchParams.get('event_id')).toBe('1');
            expect(u.searchParams.get('public_id')).toBe(id);
            calls.push(req.method());
            if(req.method()==='GET')return route.fulfill({json:{ok:true,data:{question:'2 + 3 = ?',captcha_token:'fixture',expires_in:120}}});
            return route.fulfill({json:{ok:true,message:'FORM_RECEIVED'}});
        }
        if(/^\/(?:css|js)\/[a-z0-9-]+\.(?:css|js)$/.test(u.pathname)){
            try{return route.fulfill({contentType:u.pathname.endsWith('.css')?'text/css':'application/javascript',body:readFileSync(resolve(root,'.'+u.pathname))});}
            catch{return route.abort();}
        }
        if(/^\/assets\/fonts\/[a-zA-Z0-9_.-]+\.(?:woff2?|ttf|otf)$/.test(u.pathname)){
            try{return route.fulfill({body:readFileSync(resolve(root,'.'+u.pathname))});}catch{return route.abort();}
        }
        return route.abort();
    });
    await page.goto(origin+path);
}
async function capture(page,stage,width){
    if(!process.env.BRVTAL_RSVP_VISUAL_BASE_ROOT)return;
    mkdirSync('artifacts/rsvp-2465',{recursive:true});
    await page.evaluate(()=>{if(document.activeElement instanceof HTMLElement)document.activeElement.blur();window.scrollTo(0,0);});
    await page.evaluate(()=>document.fonts.ready);
    const png=await page.screenshot({path:'artifacts/rsvp-2465/'+stage+'-'+width+'.png',fullPage:true,animations:'disabled'});
    expect(png.readUInt32BE(16)).toBe(width);
}
for(const width of [390,1440]){
    test('2465 event RSVP renderer '+width,async({page})=>{
        await page.setViewportSize({width,height:900});
        await page.emulateMedia({reducedMotion:'reduce'});
        const calls=[];
        if(process.env.BRVTAL_RSVP_VISUAL_BASE_ROOT){
            const before=await page.context().newPage();
            await before.setViewportSize({width,height:900});await before.emulateMedia({reducedMotion:'reduce'});
            await mount(before,process.env.BRVTAL_RSVP_VISUAL_BASE_ROOT,'active',calls);
            await expect(before.locator('#rsvp')).toHaveCount(0);await capture(before,'before',width);await before.close();
        }
        await mount(page,process.cwd(),'active',calls);
        const section=page.locator('#rsvp'), form=section.locator('form');
        await expect(section.getByRole('heading',{name:'Confirmar asistencia'})).toBeVisible();
        await expect(form).toBeVisible();
        await expect(form.getByRole('button',{name:'Enviar formulario'})).toBeDisabled();
        expect(await form.evaluate(n=>n.scrollWidth<=n.clientWidth)).toBeTruthy();
        expect(await form.getByRole('button',{name:'Cargar desafío'}).evaluate(n=>n.getBoundingClientRect().height>=44)).toBeTruthy();
        await capture(page,'after',width);
        await form.getByRole('button',{name:'Cargar desafío'}).focus();await page.keyboard.press('Enter');
        await expect(form.getByLabel('2 + 3 = ?')).toBeFocused();
        await form.getByLabel('2 + 3 = ?').fill('5');
        await form.getByLabel('Nombre').fill('Persona sintética');
        await form.getByLabel('Acepto el aviso de privacidad').check();
        await form.getByRole('button',{name:'Enviar formulario'}).click();
        await expect(form.getByRole('status')).toHaveText('Formulario recibido. Gracias.');
        expect(calls).toEqual(['GET','POST']);
        for(const state of ['full','unavailable','none']){
            await page.unrouteAll();await mount(page,process.cwd(),state,calls);
            await expect(page.locator('[data-public-form]')).toHaveCount(0);
            await expect(page.locator('script[src="/js/public-forms.js"]')).toHaveCount(0);
            if(state==='none')await expect(section).toHaveCount(0);
            else{
                await expect(section).toContainText(state==='full'?'Cupo completo':'Formulario no disponible.');
                await capture(page,state,width);
            }
        }
        expect(calls).toEqual(['GET','POST']);
    });
}
