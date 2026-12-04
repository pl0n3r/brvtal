// #2170: run the existing isolated Forms stack, not intercepted responses.
import {execFile} from 'node:child_process';
import {promisify} from 'node:util';
import {readFileSync,writeFileSync,renameSync} from 'node:fs';
import assert from 'node:assert/strict';

const check=(ok,label)=>assert.ok(ok,label);
const stages=['before','editor','active','full','inbox'];
if(process.env.BRVTAL_FORMS_RSVP_ONLY!=='1'){
  const {test,expect}=await import('@playwright/test');
  test('2170 real private event RSVP, editor and scoped inbox',async({},info)=>{
    test.setTimeout(420000);
    const result=await promisify(execFile)('bash',['tests/e2e/run-forms-real-stack.sh','--rsvp'],
      {timeout:400000,maxBuffer:1024*1024});
    expect(result.stdout).toContain('BRVTAL_RSVP_REAL_STACK_PASS');
    for(const width of [390,1440])for(const stage of stages){
      const path='artifacts/rsvp-2170/'+stage+'-'+width+'.png';
      const png=readFileSync(path);
      expect(png.readUInt32BE(16)).toBe(width);
      await info.attach(stage+'-'+width,{path,contentType:'image/png'});
    }
  });
}
export async function rsvpFlow(browser,adminCall,db,origin){
  check(process.env.BRVTAL_FORMS_ISOLATED==='1'&&process.env.BRVTAL_FORMS_RSVP_ONLY==='1'
    &&/^brvtal_test_forms_submit_[a-f0-9]{8}$/.test(process.env.DB_NAME),'RSVP isolated namespace');
  const context=async width=>{
    const ctx=await browser.newContext({viewport:{width,height:900},reducedMotion:'reduce'});
    await ctx.route('**/*',route=>new URL(route.request().url()).origin===origin?route.continue():route.abort());
    return ctx;
  };
  const shot=async(page,stage,width,root)=>{
    if(root){
      await root.evaluate(el=>el.scrollIntoView({block:'center',behavior:'instant'}));
      check(await root.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'responsive '+stage);
    }
    await page.evaluate(()=>{if(document.activeElement instanceof HTMLElement)document.activeElement.blur()});
    await page.screenshot({path:'/evidence/'+stage+'-'+width+'.png',animations:'disabled'});
  };
  const ownerCtx=await context(1440),owner=await ownerCtx.newPage();
  const login=async(page,role)=>{
    await page.goto(origin+'/discadmin/',{waitUntil:'domcontentloaded'});
    check(await page.evaluate(async role=>{
      const r=await fetch('/api/index.php/auth',{method:'POST',headers:{'Content-Type':'application/json'},
        body:JSON.stringify({email:role+'@example.invalid',password:'Forms synthetic password!'})});
      return r.ok&&(await r.json()).ok===true;
    },role),'real login');
  };
  await login(owner,'owner');
  const definitions='/api/admin-form-definitions.php',inbox='/api/admin-forms.php';
  const write=async body=>{
    const r=await adminCall(owner,definitions,body);
    check(r.status===200&&r.data.ok,'definition write '+body.action);
    return r.data.data;
  };
  const draft={title:'Confirmar asistencia',fields:[
    {id:'message',order:0,label:'Nombre sintético',type:'text',required:true,max_length:100},
    {id:'consent_ok',order:1,label:'Acepto aviso',type:'consent',required:true,purpose:'privacy',notice_version:'fixture-v1'}],
    privacy:{notice_version:'fixture-v1',notice_text:'Aviso sintético RSVP',purpose_key:'fixture',retention_policy_key:'fixture'},
    delivery:{actions:['form_entry_received']}};
  let row=await write({action:'create',slug:'fixture-rsvp',draft});
  const id=row.public_id,form=row.form_key;
  check(/^[a-f0-9]{32}$/.test(id)&&/^f_[a-f0-9]{32}$/.test(form),'opaque form identity');
  row=await write({action:'publish',form_key:form,revision:row.revision});
  check(row.published_version_number===1,'published form');
  writeFileSync('/fixture/approvals.next',JSON.stringify({[id]:{version_number:1,notice_version:'fixture-v1',
    purpose_key:'fixture',retention_policy_key:'fixture',retention_days:2}}),{mode:0o600});
  renameSync('/fixture/approvals.next','/fixture/approvals.json');
  db("INSERT INTO settings(setting_key,setting_value,is_json) VALUES ('indexnow','{\"enabled\":false}',1) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value),is_json=1");
  const entries=[];
  for(const width of [390,1440]){
    console.log('FORMS_PHASE RSVP '+width);
    const slug='fixture-rsvp-'+width,value='Confirmado sintético '+width;
    db("INSERT INTO events(title,slug,event_date,published_at,status,visibility,city,venue,description) VALUES ('RSVP "+width+"','"+slug+"',DATE_ADD(NOW(),INTERVAL 30 DAY),DATE_SUB(NOW(),INTERVAL 1 DAY),'published','unlisted','Pereira','Fixture','Evento sintético')");
    const event=Number(db("SELECT id FROM events WHERE slug='"+slug+"'"));
    check(Number.isSafeInteger(event)&&event>0,'event fixture identity');
    const publicCtx=await context(width),page=await publicCtx.newPage();
    const url=origin+'/events/'+slug;
    check((await page.goto(url,{waitUntil:'domcontentloaded'})).status()===200,'direct unlisted event');
    check(await page.locator('meta[name="robots"]').getAttribute('content')==='noindex,nofollow','private noindex');
    check(await page.locator('#rsvp').count()===0,'no link before configuration');
    await shot(page,'before',width);
    console.log('FORMS_PHASE RSVP editor '+width);
    await owner.setViewportSize({width,height:900});
    await owner.goto(origin+'/discadmin/?module=events',{waitUntil:'domcontentloaded'});
    // The Events workspace keeps the Content Core table hidden; edit through the visible shell grid.
    const eventRow=owner.locator('[data-grid-row-id="'+event+'"]').filter({hasText:'RSVP '+width});
    await eventRow.getByRole('button',{name:'EDIT',exact:true}).click({timeout:15000});
    await owner.locator('#eventModal.open[data-event-id="'+event+'"]').waitFor();
    await owner.locator('#eventModal [data-step="4"]').click();
    const panel=owner.locator('[data-event-rsvp]');
    await panel.locator('summary').click();
    await panel.getByText('Sin formulario vinculado.',{exact:true}).waitFor();
    await panel.getByLabel('Formulario publicado').selectOption(id);
    await panel.getByLabel('Cupo opcional').fill('1');
    const configured=owner.waitForResponse(r=>r.url()===origin+'/api/event-workflow.php?operation=rsvp'&&r.request().method()==='POST');
    await panel.getByRole('button',{name:'Guardar RSVP',exact:true}).click();
    check((await configured).status()===200,'real editor configuration');
    await panel.getByText(/Vínculo actual:.*Cupo: 1/).waitFor();
    check(db('SELECT capacity FROM event_rsvp_forms WHERE event_id='+event)==='1','durable capacity');
    await shot(owner,'editor',width,panel);
    console.log('FORMS_PHASE RSVP public submit '+width);
    await page.reload({waitUntil:'domcontentloaded'});
    const root=page.locator('#rsvp [data-form-ref="active"]');
    await root.locator('form').waitFor();
    const publicSpec=await root.evaluate(el=>JSON.parse(el.dataset.publicForm));
    check(publicSpec.id===id&&publicSpec.version===1&&publicSpec.event_id===event,'actual published RSVP binding');
    await shot(page,'active',width,root);
    await root.getByLabel('Nombre sintético').fill(value);
    await root.getByLabel('Acepto aviso').check();
    await root.getByRole('button',{name:'Cargar desafío'}).click();
    await root.getByRole('button',{name:'Renovar desafío'}).waitFor();
    const question=/^(\d+) \+ (\d+) = \?$/.exec((await root.locator('form > label').textContent()).trim());
    check(question,'real signed challenge');
    await root.getByLabel(question[0],{exact:true}).fill(String(Number(question[1])+Number(question[2])));
    await new Promise(resolve=>setTimeout(resolve,2200));
    const submitted=page.waitForResponse(r=>r.url()===origin+'/api/forms.php?public_id='+id+'&version=1&event_id='+event&&r.request().method()==='POST');
    await root.getByRole('button',{name:'Enviar formulario'}).click();
    const response=await submitted;
    check(response.status()===200&&(await response.json()).message==='FORM_RECEIVED','real RSVP submit');
    await root.getByText('Formulario recibido. Gracias.',{exact:true}).waitFor();
    const entry=db("SELECT LOWER(HEX(entry_id)) FROM event_rsvp_entries WHERE event_id="+event);
    check(/^[a-f0-9]{32}$/.test(entry)&&!entries.includes(entry),'single distinct association');
    entries.push(entry);
    check(db('SELECT COUNT(*) FROM event_rsvp_entries')===String(entries.length),'no duplicate association');
    await page.reload({waitUntil:'domcontentloaded'});
    await page.locator('#rsvp').getByText('Cupo completo',{exact:true}).waitFor();
    check(await page.locator('#rsvp form').count()===0,'full hides form');
    await shot(page,'full',width,page.locator('#rsvp'));
    console.log('FORMS_PHASE RSVP inbox '+width);
    await panel.getByRole('button',{name:'Ver confirmados',exact:true}).click();
    const workspace=owner.locator('[data-admin-module="forms"]');
    await workspace.getByRole('heading',{name:'Confirmados del evento #'+event}).waitFor();
    check(new URL(owner.url()).searchParams.get('event_id')===String(event),'scoped navigation');
    await workspace.getByText(/^1 respuestas ·/).waitFor();
    await workspace.getByRole('button',{name:'Ver respuesta '+entry,exact:true}).click();
    await workspace.getByText(value,{exact:true}).waitFor();
    const listed=await adminCall(owner,inbox+'?view=list&event_id='+event);
    check(listed.status===200&&listed.data.data.total===1&&listed.data.data.items[0].entry_id===entry,'real scoped inbox');
    const csv=await adminCall(owner,inbox,{action:'export',event_id:String(event)});
    check(csv.status===200&&csv.data.includes(entry)&&csv.data.includes(value)&&entries.filter(x=>x!==entry).every(x=>!csv.data.includes(x)),'scoped export');
    await shot(owner,'inbox',width,workspace);
    await publicCtx.close();
  }
  check(entries.length===2&&db('SELECT COUNT(*) FROM form_entries')==='2','two unique entries');
  row=await write({action:'disable',form_key:form,revision:row.revision});
  check(row.state==='disabled','disable published form');
  const ctx=await context(390),page=await ctx.newPage();
  await page.goto(origin+'/events/fixture-rsvp-390',{waitUntil:'domcontentloaded'});
  await page.locator('#rsvp').getByText('Formulario no disponible.',{exact:true}).waitFor();
  check(await page.locator('#rsvp form').count()===0,'disabled hides form');
  await ctx.close();await ownerCtx.close();
  console.log('FORMS_RSVP_RECEIPT: private event, editor, signed submit, capacity, historical scoped inbox and export at 390 and 1440');
}
