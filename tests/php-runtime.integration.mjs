import { randomBytes } from 'node:crypto';
const qaPassword = process.env.QA_FIXTURE_PASSWORD;
if (!qaPassword) throw new Error('QA_FIXTURE_PASSWORD is required');
const temporaryPassword = () => randomBytes(24).toString('hex');
const staffPassword = temporaryPassword();
const changedPassword = temporaryPassword();
import assert from 'node:assert/strict';
import fs from 'node:fs';
const base='http://127.0.0.1:22861'; // Deliberately not configurable: never production.
const results=[];
async function request(method,path,body,token,member=false){
  const headers={};
  if(body!==undefined) headers['Content-Type']='application/json';
  if(token) headers[member?'X-Community-Token':'X-Admin-Token']=token;
  const start=Date.now();
  const response=await fetch(base+path,{method,headers,body:body===undefined?undefined:JSON.stringify(body),signal:AbortSignal.timeout(10000)});
  const text=await response.text();
  let data;try{data=JSON.parse(text)}catch{data={notJson:true}}
  return {status:response.status,data,ms:Date.now()-start};
}
async function check(name,fn){try{await fn();results.push({name,status:'PASS'});console.log('PASS',name)}catch(error){results.push({name,status:'FAIL',error:error.message});console.log('FAIL',name,error.message)}}
const suffix=Date.now().toString().slice(-8);
const health=await request('GET','/api/_cloudways/health');
assert.equal(health.data.database,'mariadb');
const login=await request('POST','/api/admin/login',{email:'super@qa.invalid',password:qaPassword});
assert.equal(login.status,200); assert.ok(login.data.token);
const admin=login.data.token;
const editorLogin=await request('POST','/api/admin/login',{email:'editor@qa.invalid',password:qaPassword});
assert.equal(editorLogin.status,200); const editor=editorLogin.data.token;
await check('admin and editor login',async()=>assert.ok(editor));
await check('anonymous admin list rejected',async()=>assert.equal((await request('GET','/api/admin/jobs')).status,401));
await check('tampered admin token rejected',async()=>assert.equal((await request('GET','/api/admin/jobs',undefined,admin+'x')).status,401));
await check('editor can read jobs',async()=>assert.equal((await request('GET','/api/admin/jobs',undefined,editor)).status,200));
await check('editor cannot read credential settings',async()=>assert.equal((await request('GET','/api/admin/site-settings',undefined,editor)).status,403));
await check('X integration is authenticated, settings readable and real publishing blocked without configuration',async()=>{
 const root='/api/admin/twitter';
 assert.equal((await request('GET',root+'/status')).status,401);
 assert.equal((await request('GET',root+'/status',undefined,editor)).status,403);
 const status=await request('GET',root+'/status',undefined,admin);assert.equal(status.status,200);assert.equal(status.data.configured,false);
 const settings=await request('GET',root+'/settings',undefined,admin);assert.equal(settings.status,200);assert.equal(typeof settings.data.enabled,'boolean');
 assert.equal((await request('PUT',root+'/settings',{autoBlog:true},admin)).status,409);
 assert.equal((await request('PUT',root+'/settings',{rateLimitPerHour:6},admin)).status,200);
 assert.equal((await request('GET',root+'/posts',undefined,admin)).status,200);
 assert.equal((await request('GET',root+'/preview?contentType=blog&contentId=999999999',undefined,admin)).status,404);
});
await check('editor cannot elevate role',async()=>assert.equal((await request('PATCH','/api/admin/admins/2',{role:'super'},editor)).status,403));
await check('super_admin staff can administer jobs and save permissions', async () => {
  const created = await request('POST', '/api/admin/admins', {
    name: 'Test administrator', username: `full-admin-${suffix}`, password: staffPassword, role: 'super_admin',
  }, admin);
  assert.equal(created.status, 201);
  const path = `/api/admin/admins/${created.data.id}`;
  const signedIn = await request('POST', '/api/admin/login', { email: created.data.username, password: staffPassword });
  assert.equal(signedIn.status, 200);
  const session = signedIn.data.token;
  let job;
  let organization;
  try {
    assert.equal((await request('GET', '/api/admin/me', undefined, session)).data.isSuperAdmin, true);
    for (const resource of ['jobs', 'organizations', 'organization-types', 'results', 'blog', 'categories', 'admins', 'support/tickets', 'announcements', 'pages', 'seo', 'faq', 'media']) {
      const loaded = await request('GET', `/api/admin/${resource}`, undefined, session);
      assert.equal(loaded.status, 200, resource);
      assert.ok(Array.isArray(loaded.data), resource);
    }
    assert.equal(typeof (await request('GET', '/api/admin/support/open-count', undefined, session)).data.openComplaints, 'number');
    assert.equal(typeof (await request('GET', '/api/admin/analytics', undefined, session)).data.totalJobs, 'number');
    assert.equal((await request('PATCH', `${path}/permissions`, { permissions: { jobs: { view: true } } }, editor)).status, 403);
    const permissions = await request('PATCH', `${path}/permissions`, { permissions: { jobs: { view: true } }, name: 'Ignored' }, session);
    assert.equal(permissions.status, 200);
    assert.equal(permissions.data.name, 'Test administrator');
    assert.deepEqual(JSON.parse(permissions.data.permissions), { jobs: { view: true } });
    const org = await request('POST', '/api/admin/organizations', { name: `QA organization ${suffix}`, type: 'government', logo: '/images/organizations/qa.png' }, session);
    assert.equal(org.status, 201);
    organization = org.data.id;
    const createdJob = await request('POST', '/api/admin/jobs', {
      title: `QA published job ${suffix}`, company: org.data.name, organizationId: organization, category: 'civil', date: '2026-12-20',
      description: '<p>QA job</p>', applyUrl: 'https://example.invalid/job', sourceUrl: 'https://example.invalid/source', linkType: 'url',
      status: 'published', isFeatured: true, deadlineDate: '2099-12-31',
    }, session);
    assert.equal(createdJob.status, 201);
    job = createdJob.data.id;
    assert.ok((await request('GET', '/api/jobs')).data.some(row => row.id === job));
    for (const path of ['/api/jobs', '/api/jobs/featured', `/api/organizations/${organization}/jobs`]) {
      const row = (await request('GET', path)).data.find(item => item.id === job);
      assert.equal(row.organization.id, organization);
      assert.equal(row.organization.logo, org.data.logo);
    }
    assert.equal((await request('GET', `/api/jobs/${job}`)).data.organization.logo, org.data.logo);
    assert.ok((await request('GET', '/api/jobs/featured')).data.some(row => row.id === job));
    assert.equal((await request('PUT', `/api/admin/jobs/${job}`, { title: 'QA job updated' }, session)).status, 200);
    assert.equal((await request('GET', `/api/jobs/${job}`)).data.title, 'QA job updated');
    assert.equal((await request('PUT', `/api/admin/jobs/${job}`, { status: 'draft' }, session)).status, 200);
    assert.equal((await request('GET', `/api/jobs/${job}`)).status, 404);
    const newPassword = changedPassword;
    assert.equal((await request('POST', '/api/admin/change-password', { currentPassword: temporaryPassword(), newPassword }, session)).status, 400);
    assert.equal((await request('POST', '/api/admin/change-password', { currentPassword: staffPassword, newPassword }, session)).status, 200);
    assert.equal((await request('POST', '/api/admin/login', { email: created.data.username, password: newPassword })).status, 200);
    assert.equal((await request('GET', '/api/admin/profile', undefined, session)).data.name, created.data.name);
  } finally {
    if (job) await request('DELETE', `/api/admin/jobs/${job}`, undefined, admin);
    if (organization) await request('DELETE', `/api/admin/organizations/${organization}`, undefined, admin);
    assert.equal((await request('DELETE', path, undefined, admin)).data.success, true);
  }
});
await check('homepage settings are reflected in the public API and maintenance mode preserves admin access', async () => {
  const initial = await request('GET', '/api/admin/homepage-settings', undefined, admin);
  assert.equal(initial.status, 200);
  const settings = { ...(initial.data ?? (await request('GET', '/api/homepage-settings')).data) };
  settings.hero = { ...settings.hero, title: 'اختبار حفظ العنوان' };
  assert.equal((await request('POST', '/api/admin/homepage-settings', settings, admin)).status, 200);
  assert.equal((await request('GET', '/api/homepage-settings')).data.hero.title, settings.hero.title);
  const state = await request('GET', '/api/admin/site-settings', undefined, admin);
  assert.equal(state.status, 200);
  try {
    const active = await request('PUT', '/api/admin/site-settings', { maintenanceMode: true, maintenanceMessage: 'وضع صيانة تجريبي' }, admin);
    assert.equal(active.status, 200);
    assert.equal((await fetch(base + '/')).status, 503);
    assert.equal((await fetch(base + '/admin')).status, 200);
  } finally {
    assert.equal((await request('PUT', '/api/admin/site-settings', state.data, admin)).status, 200);
    if (initial.data) await request('POST', '/api/admin/homepage-settings', initial.data, admin);
  }
});
await check('weekly generation and replacement publish a single summary for the day', async () => {
  const generated = await request('POST', '/api/admin/weekly-summary/generate', { replace: true }, admin);
  assert.ok([200, 201].includes(generated.status));
  const id = generated.data.id;
  assert.equal((await request('GET', '/api/weekly-summary/latest')).data.id, id);
  assert.equal((await request('POST', '/api/admin/weekly-summary/generate', { replace: false }, admin)).status, 409);
  assert.equal((await request('POST', '/api/admin/weekly-summary/generate', { replace: true }, admin)).data.id, id);
});
await check('staff creation and password updates allow login by username', async () => {
  const username = `dot-${suffix}`;
  const password = temporaryPassword();
  const replacement = temporaryPassword();
  const form = { userId: '', name: 'dot', username, email: '', role: 'editor', isActive: true };
  const created = await request('POST', '/api/admin/admins', { ...form, password }, admin);
  assert.equal(created.status, 201);
  const path = `/api/admin/admins/${created.data.id}`;
  const signIn = (candidate) => request('POST', '/api/admin/login', { email: username, password: candidate });
  try {
    assert.match(created.data.userId, /^admin_/);
    assert.equal(created.data.hasPassword, true);
    assert.equal(Object.hasOwn(created.data, 'password'), false);
    const list = await request('GET', '/api/admin/admins', undefined, admin);
    const saved = list.data.find((row) => row.id === created.data.id);
    assert.equal(saved.hasPassword, true);
    assert.equal(Object.hasOwn(saved, 'password'), false);
    const signedIn = await signIn(password);
    assert.equal(signedIn.status, 200);
    assert.equal((await request('GET', '/api/admin/me', undefined, signedIn.data.token)).data.name, 'dot');
    assert.equal((await request('PUT', path, { ...form, password: '' }, admin)).status, 200);
    assert.equal((await signIn(password)).status, 200);
    assert.equal((await request('PUT', path, { password: 'short' }, admin)).status, 400);
    assert.equal((await request('PUT', path, { password: replacement }, admin)).status, 200);
    assert.equal((await signIn(password)).status, 401);
    assert.equal((await signIn(replacement)).status, 200);
  } finally {
    assert.equal((await request('DELETE', path, undefined, admin)).data.success, true);
  }
});
await check('editor cannot delete job',async()=>assert.equal((await request('DELETE','/api/admin/jobs/999999',undefined,editor)).status,403));
await check('editor cannot publish blog',async()=>assert.equal((await request('POST','/api/admin/blog',{status:'published'},editor)).status,403));
let blogId;
await check('admin creates draft blog',async()=>{
 const r=await request('POST','/api/admin/blog',{title:'QA draft '+suffix,slug:'qa-'+suffix,date:'2026-09-06',category:'qa',author:'QA',content:'<p>اختبار آمن</p>',status:'draft'},admin);
 assert.equal(r.status,201);blogId=r.data.id;
});
if(blogId){
 await check('public cannot read draft blog by id',async()=>assert.equal((await request('GET',`/api/blog/${blogId}`)).status,404));
 await check('admin publishes blog',async()=>assert.equal((await request('PATCH',`/api/admin/blog/${blogId}`,{status:'published'},admin)).status,200));
  await check('public reads published blog',async()=>assert.equal((await request('GET',`/api/blog/${blogId}`)).status,200));
  await check('editor cannot silently edit published content',async()=>assert.equal((await request('PATCH',`/api/admin/blog/${blogId}`,{title:'must reject'},editor)).status,403));
 await check('QA alias delete remains recoverable',async()=>{assert.equal((await request('DELETE',`/api/_cloudways/admin/blog/${blogId}`,undefined,admin)).status,200);const r=await request('GET',`/api/admin/blog/${blogId}`,undefined,admin);assert.equal(r.status,200);assert.ok(r.data.trashedAt)});
 await check('blog restore returns the article to a private draft', async () => {
  assert.equal((await request('POST', `/api/admin/trash/blogs/${blogId}/restore`, {}, admin)).status, 200);
  const restored = await request('GET', `/api/admin/blog/${blogId}`, undefined, admin);
  assert.equal(restored.data.status, 'draft');
  assert.equal(restored.data.trashedAt, null);
  assert.equal((await request('GET', `/api/blog/${blogId}`)).status, 404);
 });
}
await check('update absent job returns 404, not 500',async()=>assert.equal((await request('PATCH','/api/admin/jobs/999999',{title:'QA absent'},admin)).status,404));
await check('invalid calendar expiry is rejected',async()=>assert.equal((await request('POST','/api/admin/jobs',{title:'QA invalid date',company:'QA',date:'2026-09-06',category:'civil',applyUrl:'https://example.invalid',sourceUrl:'https://example.invalid',deadlineDate:'2026-02-31'},admin)).status,400));
let member;
await check('register synthetic member',async()=>{const r=await request('POST','/api/community/register',{username:'qa'+suffix,email:'qa'+suffix+'@example.invalid',displayName:'عضو اختبار',phone:'0500000000',password:qaPassword});assert.equal(r.status,201);member=r.data.token;assert.ok(member)});
if(member){
 await check('member announcements follow publication and audience and produce one notification', async () => {
  const created = await request('POST', '/api/admin/announcements', { title: `QA announcement ${suffix}`, body: 'QA', targetAudience: 'members', status: 'draft' }, admin);
  assert.equal(created.status, 201);
  const id = created.data.id;
  const path = `/api/admin/announcements/${id}`;
  try {
    assert.equal((await request('GET', `/api/announcements/${id}`, undefined, member, true)).status, 404);
    for (const title of [created.data.title, 'QA updated announcement']) {
      assert.equal((await request('PUT', path, { status: 'active', title }, admin)).status, 200);
    }
    assert.equal((await request('GET', `/api/announcements/${id}`)).status, 404);
    assert.equal((await request('GET', `/api/announcements/${id}`, undefined, member, true)).data.title, 'QA updated announcement');
    assert.ok((await request('GET', '/api/announcements', undefined, member, true)).data.some(row => row.id === id));
    const notifications = await request('GET', '/api/community/notifications', undefined, member, true);
    assert.equal(notifications.data.filter(row => row.type === 'announcement' && row.postId === id).length, 1);
    assert.equal((await request('GET', '/api/admin/announcements/read-stats', undefined, admin)).data[id].readCount, 0);
  } finally {
    await request('DELETE', path, undefined, admin);
  }
 });
 await check('bank transfer details require member authentication',async()=>{
  assert.equal((await request('GET','/api/store/bank-transfer')).status,401);
  const authorized=await request('GET','/api/store/bank-transfer',undefined,member,true);
  assert.equal(authorized.status,200);assert.equal(authorized.data.available,true);
  assert.equal(authorized.data.bank.bankName,'QA TEST ONLY');
 });
 await check('bank settings are super-only, require explicit confirmation and validate the IBAN checksum',async()=>{
  const path='/api/admin/store/bank-transfer';
  assert.equal((await request('GET',path,undefined,editor)).status,403);
  const before=await request('GET',path,undefined,admin);assert.equal(before.status,200);assert.equal(before.data.available,true);assert.equal(before.data.bank,undefined);
  const fixture={bankName:'QA TEST ONLY',accountHolder:'QA TEST ONLY',accountNumber:'0'.repeat(18),iban:'SA'+'0'.repeat(22)};
  assert.equal((await request('PUT',path,{...fixture,confirmed:false},admin)).status,400);
  assert.equal((await request('PUT',path,{...fixture,confirmed:true},admin)).status,400);
  // Synthetic, non-payable bank code 00 and all-zero account; derive the check digits.
  const bban='0'.repeat(20),check=String(98-Number(BigInt(bban+'281000')%97n)).padStart(2,'0');
  const valid={...fixture,iban:'SA'+check+bban,confirmed:true};
  assert.equal((await request('PUT',path,valid,admin)).status,200);
  const buyer=await request('GET','/api/store/bank-transfer',undefined,member,true);
  assert.equal(buyer.data.bank.iban,valid.iban);
 });
 await check('disabled CV provider refuses upload without using member credits',async()=>{
  const before=await request('GET','/api/cv-analysis/usage',undefined,member,true);assert.equal(before.status,200);assert.equal(before.data.available,false);
  assert.equal((await request('POST','/api/jobs/1/analyze-cv',{})).status,401);
  const result=await request('POST','/api/jobs/1/analyze-cv',{},member,true);assert.equal(result.status,503);
  const after=await request('GET','/api/cv-analysis/usage',undefined,member,true);assert.deepEqual(after.data,before.data);
 });
 await check('order price and product name are authoritative server data',async()=>{
  const slug='qa-service-'+suffix;
  const service=await request('POST','/api/admin/services',{slug,title:'QA canonical service',price:150,isActive:true},admin);assert.equal(service.status,201);
  const form=new FormData();
  form.append('file',new Blob([Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLbtAAAAABJRU5ErkJggg==','base64')],{type:'image/png'}),'qa.png');
  const uploaded=await fetch(base+'/api/media/upload',{method:'POST',headers:{'X-Community-Token':member},body:form});
  assert.equal(uploaded.status,200);const receiptUrl=(await uploaded.json()).url;
  const order=await request('POST','/api/service-orders',{serviceSlug:slug,serviceName:'forged',amount:-999,customerName:'QA',customerPhone:'0500000000',receiptUrl},member,true);
  assert.equal(order.status,201);assert.equal(order.data.amount,150);assert.equal(order.data.serviceName,'QA canonical service');
 });
 await check('unknown service cannot create an order',async()=>assert.equal((await request('POST','/api/service-orders',{serviceSlug:'qa-missing-'+suffix,customerName:'QA',customerPhone:'0500000000'},member,true)).status,404));
 await check('unknown service variant cannot create an order',async()=>assert.equal((await request('POST','/api/service-orders',{serviceSlug:'qa-service-'+suffix,serviceVariant:'forged',customerName:'QA',customerPhone:'0500000000'},member,true)).status,400));
 await check('member cannot access admin API',async()=>assert.equal((await request('GET','/api/admin/jobs',undefined,member,true)).status,401));
 let ticket;
 await check('member creates support ticket',async()=>{const r=await request('POST','/api/support/tickets',{subject:'QA '+suffix,type:'inquiry',message:'رسالة اختبار محلية'},member,true);assert.equal(r.status,201);ticket=r.data.id;assert.ok(ticket)});
 if(ticket){
  await check('admin sees ticket conversation contract',async()=>{const r=await request('GET',`/api/admin/support/tickets/${ticket}`,undefined,admin);assert.equal(r.status,200);assert.ok(r.data.ticket);assert.ok(Array.isArray(r.data.replies))});
  await check('editor with support permission replies',async()=>assert.equal((await request('POST',`/api/admin/support/tickets/${ticket}/reply`,{message:'رد اختبار محلي'},editor)).status,201));
  await check('member reads admin reply',async()=>{const r=await request('GET',`/api/support/tickets/${ticket}`,undefined,member,true);assert.equal(r.status,200);assert.ok(r.data.replies.some(x=>x.senderType==='admin'))});
  await check('different member cannot read another ticket (IDOR)',async()=>{const other=await request('POST','/api/community/register',{username:'qb'+suffix,email:'qb'+suffix+'@example.invalid',displayName:'عضو ثان',phone:'0500000000',password:qaPassword});assert.equal(other.status,201);assert.equal(other.data.member.phone,'0500000000');assert.equal((await request('GET',`/api/support/tickets/${ticket}`,undefined,other.data.token,true)).status,404)});
  await check('close ticket then reject member reply',async()=>{assert.equal((await request('PUT',`/api/admin/support/tickets/${ticket}/status`,{status:'closed'},admin)).status,200);assert.equal((await request('POST',`/api/support/tickets/${ticket}/reply`,{message:'must reject'},member,true)).status,400)});
 }
 await check('banned member loses access across token consumers',async()=>{const me=await request('GET','/api/community/me',undefined,member,true);assert.equal(me.data.member.phone,'0500000000');assert.equal((await request('PATCH',`/api/admin/community/members/${me.data.member.id}`,{isBanned:true},admin)).status,200);for(const path of ['/api/support/tickets','/api/community/favorites','/api/community/my-orders','/api/cv-analysis/history'])assert.equal((await request('GET',path,undefined,member,true)).status,401,path)});
 await check('member logout invalidates token',async()=>{assert.equal((await request('POST','/api/community/logout',{},member,true)).status,200);assert.equal((await request('GET','/api/support/tickets',undefined,member,true)).status,401)});
}
await check('reply to nonexistent ticket returns 404',async()=>assert.equal((await request('POST','/api/admin/support/tickets/999999/reply',{message:'QA must reject'},admin)).status,404));
await check('public employer submission persists pending job',async()=>{const r=await request('POST','/api/employer-jobs',{title:'QA employer '+suffix,company:'QA',description:'Local fixture',contactValue:'qa@example.invalid',submitterName:'QA',submitterEmail:'qa@example.invalid'});assert.equal(r.status,201);assert.ok(r.data.id);const saved=await request('GET',`/api/admin/employer-jobs/${r.data.id}`,undefined,admin);assert.equal(saved.data.status,'pending');const publicRows=await request('GET','/api/employer-jobs');assert.ok(!publicRows.data.some(j=>j.id===r.data.id));});
await check('unauthenticated upload request rejected',async()=>assert.equal((await request('POST','/api/uploads/request-url',{name:'qa.txt'})).status,401));
await check('authorized upload bytes can be downloaded from returned path',async()=>{
 const allocated=await request('POST','/api/uploads/request-url',{name:'qa.txt',size:17,contentType:'text/plain'},admin);assert.equal(allocated.status,200);
 const put=await fetch(base+allocated.data.uploadURL,{method:'PUT',headers:{'X-Admin-Token':admin,'Content-Type':'text/plain'},body:'QA local fixture\n'});assert.equal(put.status,200);const stored=await put.json();assert.match(stored.url,/^\/uploads\//);const download=await fetch(base+stored.url);assert.equal(download.status,200);assert.equal(await download.text(),'QA local fixture\n');
});
const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a9SMAAAAASUVORK5CYII=', 'base64');
await check('public PNG works through both the stored and legacy URLs for a visitor', async () => {
  const allocated = await request('POST', '/api/uploads/request-url', { name: 'logo.png' }, admin);
  assert.equal(allocated.status, 200);
  const response = await fetch(base + allocated.data.uploadURL, { method: 'PUT', headers: { 'X-Admin-Token': admin, 'Content-Type': 'image/png' }, body: png });
  assert.equal(response.status, 200);
  const { url } = await response.json();
  for (const publicPath of [url, '/api/objects' + url]) {
    const image = await fetch(base + publicPath);
    assert.equal(image.status, 200);
    assert.match(image.headers.get('Content-Type'), /^image\/png\b/);
    assert.deepEqual(Buffer.from(await image.arrayBuffer()), png);
  }
  const head = await fetch(base + '/api/objects' + url, { method: 'HEAD' });
  assert.equal(head.status, 200);
  assert.equal(await head.text(), '');
});
await check('receipt uploads remain private to the owner and authorized order staff', async () => {
  const credentials = (name) => ({ username: name + suffix, email: name + suffix + '@example.invalid', displayName: name, phone: '0500000000', password: qaPassword });
  const ownerRegistration = await request('POST', '/api/community/register', credentials('rcpt'));
  const otherRegistration = await request('POST', '/api/community/register', credentials('othr'));
  assert.equal(ownerRegistration.status, 201);
  assert.equal(otherRegistration.status, 201);
  const owner = ownerRegistration.data.token;
  const other = otherRegistration.data.token;
  const form = new FormData();
  form.set('file', new Blob([png], { type: 'image/png' }), 'receipt.png');
  const upload = await fetch(base + '/api/media/upload', { method: 'POST', headers: { 'X-Community-Token': owner, 'X-Admin-Token': admin }, body: form });
  assert.equal(upload.status, 200);
  const { url } = await upload.json();
  assert.match(url, /^\/api\/private-uploads\/member-/);
  assert.match(url, /\/file$/);
  assert.equal((await fetch(base + url.replace(/\/file$/, ''), { redirect: 'manual' })).status, 307);
  assert.equal((await fetch(base + url)).status, 401);
  assert.equal((await fetch(base + url, { headers: { 'X-Community-Token': other } })).status, 404);
  assert.equal((await fetch(base + url, { headers: { 'X-Admin-Token': editor } })).status, 404);
  assert.equal((await fetch(base + url.replace('/api/private-uploads/', '/api/objects/uploads/'))).status, 404);
  for (const headers of [{ 'X-Community-Token': owner }, { 'X-Admin-Token': admin }]) {
    const download = await fetch(base + url, { headers });
    assert.equal(download.status, 200);
    assert.equal(download.headers.get('Cache-Control'), 'private, no-store');
    assert.deepEqual(Buffer.from(await download.arrayBuffer()), png);
  }
});
await check('disguised executable upload is rejected',async()=>{
 const file=new FormData();file.set('file',new Blob(['<?php echo "unsafe"; ?>'],{type:'image/png'}),'fake.png');const response=await fetch(base+'/api/media/upload',{method:'POST',headers:{'X-Admin-Token':admin},body:file});assert.equal(response.status,400);
});
await check('admin logout invalidates token',async()=>{assert.equal((await request('POST','/api/admin/logout',{},admin)).status,200);assert.equal((await request('GET','/api/admin/jobs',undefined,admin)).status,401)});
fs.mkdirSync('docs/readiness',{recursive:true});
fs.writeFileSync('docs/readiness/php-runtime-results.json',JSON.stringify({at:new Date().toISOString(),base,results},null,2));
console.log({passed:results.filter(x=>x.status==='PASS').length,failed:results.filter(x=>x.status==='FAIL').length});
process.exitCode=results.some(x=>x.status==='FAIL')?1:0;
