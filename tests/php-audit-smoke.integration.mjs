import fs from 'node:fs';
import assert from 'node:assert/strict';
const base='http://127.0.0.1:22861';
const rows=[];
async function req(path, token, member=false, body, method=body?'POST':'GET') {
 const r=await fetch(base+path,{method,headers:{...(token?{[member?'X-Community-Token':'X-Admin-Token']:token}:{}),...(body?{'Content-Type':'application/json'}:{})},body:body?JSON.stringify(body):undefined,signal:AbortSignal.timeout(10000)});
 const raw=await r.text(); let data;try{data=JSON.parse(raw)}catch{}
 return {status:r.status,data,raw,headers:r.headers};
}
const login=await req('/api/admin/login',null,false,{email:'super@qa.invalid',password:'Readiness-test-2026!'});
assert.equal(login.status,200);const admin=login.data.token;
const suffix=Date.now().toString().slice(-8);
const memberReg=await req('/api/community/register',null,false,{username:'smk'+suffix,email:'smoke'+suffix+'@example.invalid',displayName:'QA Smoke',phone:'0500000000',password:'Readiness-test-2026!'});
const member=memberReg.data?.token;
assert.ok(member, 'synthetic member registration: '+memberReg.status+' '+JSON.stringify(memberReg.data));
async function probe(path,kind,token=null,isMember=false) {
 try {
 const r=await req(path,token,isMember);
 const pass=r.status===200&&(kind==='route'?r.raw.includes('/assets/index-')&&r.headers.get('content-type')?.includes('text/html'):r.headers.get('content-type')?.includes('application/json')&&r.data!==undefined);
 rows.push({kind,path,status:r.status,pass,...(!pass?{detail:r.data?.message??r.raw.slice(0,80)}:{})});
 }catch(e){rows.push({kind,path,status:0,pass:false,detail:e.message})}
}
const routes=JSON.parse(fs.readFileSync('cloudways/public_html/frontend-routes.json','utf8'));
for(const pattern of routes) if(!pattern.includes(':')) await probe(pattern,'route');
const publicPaths=['categories','organizations','organization-types','blog','blog-categories','faq','faq/categories','jobs','jobs/featured','jobs/related','jobs/suggestions?q=qa','employer-jobs','employer-jobs-all','employer-jobs/closed','results','ads/smart','announcements','pages','homepage-settings','market-indicators','online/count','seo/page?path=/','seo-settings','weekly-summary/latest','weekly-summary/all','weekly-summary/subscribers-count','weekly-summary/top-employer-jobs','weekly-summary/top-blog-posts','weekly-summary/weekly-market-indicators','services','community/categories','community/stats','community/posts',];
for(const p of publicPaths) await probe('/api/'+p,'public');
const adminPaths=['admins','ads','analytics','announcements','announcements/read-stats','blog','blog-categories','categories','community/categories','community/members','community/moderator-permissions','community/moderator-requests','community/moderators','community/posts','community/ranks','community/reports','community/stats','credit-adjustments','employer-job-reports','employer-jobs','faq','faq/categories','homepage-settings','job-applications','job-reports','jobs','me','media','media/trash','member-credits','organization-types','organizations','pages','permissions','results','seo','service-orders','services','site-settings','support/open-count','support/tickets','weekly-summary/subscribers'];
for(const p of [...adminPaths,'store/report','store/report/detailed'])await probe('/api/admin/'+p,'admin',admin);
for(const p of ['me','favorites','follows/organizations','job-alert-points','job-alerts','job-credits','my-comments','my-job-applications','my-orders','my-posts','notifications','notifications/announcements/unread-count','notifications/unread-count', 'favorites/ids'])await probe('/api/community/'+p,'member',member,true);
for(const p of ['cv-analysis/history','cv-analysis/usage','support/tickets','weekly-summary/subscription-status'])await probe('/api/'+p,'member',member,true);
async function check(path, fn) {
 try { await fn(); rows.push({kind:'functional',path,pass:true}); }
 catch(e) { rows.push({kind:'functional',path,pass:false,detail:e.message}); }
}
await check('member profile validates and only edits own fields',async()=>{
 const updated=await req('/api/community/profile',member,true,{displayName:'QA Updated',bio:'Synthetic audit',phone:'0500000001',role:'admin'},'PUT');
 assert.equal(updated.status,200);assert.equal(updated.data.member.displayName,'QA Updated');assert.equal(updated.data.member.role,'new_member');assert.ok(!('password' in updated.data.member));
 assert.equal((await req('/api/community/profile',null,true,{displayName:'Unauthorized'},'PUT')).status,401);
 assert.equal((await req('/api/community/profile',member,true,{phone:'invalid'},'PUT')).status,400);
});
await check('member password change verifies current password and works on next login',async()=>{
 const path='/api/community/change-password';
 assert.equal((await req(path,member,true,{currentPassword:'wrong',newPassword:'QA-new-pass-2026!'},'PUT')).status,400);
 assert.equal((await req(path,member,true,{currentPassword:'Readiness-test-2026!',newPassword:'QA-new-pass-2026!'},'PUT')).status,200);
 assert.equal((await req('/api/community/login',null,true,{emailOrUsername:'smk'+suffix,password:'Readiness-test-2026!'})).status,401);
 assert.equal((await req('/api/community/login',null,true,{emailOrUsername:'smk'+suffix,password:'QA-new-pass-2026!'})).status,200);
});
await check('media category, trash, restore, permanent record removal',async()=>{
 const created=await req('/api/admin/media',admin,false,{name:'QA media',filename:'qa.png',objectPath:'/qa.png',url:'/qa.png',category:'general'});
 assert.equal(created.status,201);const id=created.data.id,path='/api/admin/media/'+id;
 assert.equal((await req(path,admin,false,{category:'blog'},'PUT')).status,200);
 assert.ok((await req('/api/admin/media?category=blog',admin)).data.some(x=>x.id===id));
 assert.ok(!(await req('/api/admin/media?category=general',admin)).data.some(x=>x.id===id));
 assert.equal((await req(path+'/permanent',admin,false,undefined,'DELETE')).status,404);
 assert.equal((await req(path,admin,false,undefined,'DELETE')).status,200);
 assert.ok(!(await req('/api/admin/media',admin)).data.some(x=>x.id===id));
 assert.ok((await req('/api/admin/media/trash',admin)).data.some(x=>x.id===id));
 assert.equal((await req(path+'/restore',admin,false,{},'POST')).status,200);
 assert.ok((await req('/api/admin/media?category=blog',admin)).data.some(x=>x.id===id));
 await req(path,admin,false,undefined,'DELETE');
 assert.equal((await req(path+'/permanent',admin,false,undefined,'DELETE')).status,200);
 assert.equal((await req(path,admin)).status,404);
});
await check('smart ad returns the edited ad object and excludes deleted ads',async()=>{
 const r=await req('/api/admin/ads',admin,false,{title:'QA ad',priority:999999,isActive:true});
 assert.equal(r.status,201);const id=r.data.id,path='/api/admin/ads/'+id;
 try{
  assert.equal((await req(path,admin,false,{title:'QA edited ad'},'PATCH')).status,200);
  const ad=(await req('/api/ads/smart')).data;assert.ok(ad&&!Array.isArray(ad));assert.equal(ad.id,id);assert.equal(ad.title,'QA edited ad');
 }finally{assert.equal((await req(path,admin,false,undefined,'DELETE')).status,200)}
 assert.ok(!(await req('/api/admin/ads',admin)).data.some(x=>x.id===id));
 assert.notEqual((await req('/api/ads/smart')).data?.id,id);
});
for(const [resource,create,edit,field] of [
 ['categories',{name:'QA category',slug:'qa-'+suffix},{name:'QA edited'},'name'],
 ['organization-types',{label:'QA type',value:'qa-'+suffix},{label:'QA edited'},'label'],
 ['blog-categories',{name:'QA blog category',slug:'qa-'+suffix},{name:'QA edited'},'name'],
 ['faq/categories',{name:'QA FAQ category',slug:'qa-'+suffix},{name:'QA edited'},'name'],
 ['faq',{question:'QA question',answer:'QA answer'},{question:'QA edited'},'question'],
 ['seo',{pagePath:'/qa-'+suffix,title:'QA title'},{title:'QA edited'},'title'],
 ['pages',{title:'QA page',slug:'qa-'+suffix,content:'QA',status:'draft'},{title:'QA edited'},'title'],
 ['results',{title:'QA result',org:'QA',type:'qa',date:'2026-12-22',status:'draft'},{title:'QA edited'},'title'],
 ['announcements',{title:'QA notice',body:'QA',status:'draft',targetAudience:'all'},{title:'QA edited'},'title'],
]) {
 await check('CRUD '+resource,async()=>{
  const r=await req('/api/admin/'+resource,admin,false,create);assert.equal(r.status,201,JSON.stringify(r.data));
  const path='/api/admin/'+resource+'/'+r.data.id;
  try {assert.equal((await req(path,admin,false,edit,'PATCH')).status,200);assert.equal((await req(path,admin)).data[field],'QA edited');}
  finally {assert.equal((await req(path,admin,false,undefined,'DELETE')).status,200);}
  const deleted=await req(path,admin);assert.ok(deleted.status===404 || deleted.data.status==='trash');
 });
}
await check('community post lifecycle, replies, reactions and reports',async()=>{
 const category=await req('/api/admin/community/categories',admin,false,{name:'QA Community',slug:'qa-community-'+suffix,isActive:true});
 assert.equal(category.status,201);const cid=category.data.id;
 const post=await req('/api/community/posts',member,true,{title:'QA test post',content:'QA synthetic post',categoryId:cid});
 assert.equal(post.status,201);const path='/api/community/posts/'+post.data.id;
 try {
  const detail=await req(path,member,true);assert.equal(detail.status,200);assert.equal(detail.data.member.displayName,'QA Updated');assert.equal(detail.data.category.id,cid);
  assert.equal((await req(path,member,true,{title:'QA changed',content:'QA edited content'},'PUT')).status,200);
  assert.equal((await req(path+'/comments',member,true,{content:'QA comment'})).status,201);
  assert.equal((await req(path+'/like',member,true,{})).data.liked,true);
  assert.equal((await req(path+'/like',member,true,{})).data.liked,false);
  assert.equal((await req('/api/community/report',member,true,{postId:post.data.id,reason:'QA test report'})).status,201);
  assert.equal((await req('/api/community/report',member,true,{postId:post.data.id,reason:'QA repeat'})).status,409);
  assert.equal((await req('/api/community/moderator-requests',member,true,{categoryId:cid,reason:'QA request'})).status,201);
  assert.equal((await req(path,null,true,undefined,'DELETE')).status,401);
 } finally {assert.equal((await req(path,member,true,undefined,'DELETE')).status,200);}
 assert.equal((await req(path,member,true)).status,404);
});
fs.mkdirSync('docs/readiness',{recursive:true});
fs.writeFileSync('docs/readiness/audit-smoke.json',JSON.stringify(rows,null,2));
console.log(JSON.stringify({count:rows.length,passed:rows.filter(x=>x.pass).length,failed:rows.filter(x=>!x.pass)},null,2));
process.exitCode=rows.some(x=>!x.pass)?1:0;




