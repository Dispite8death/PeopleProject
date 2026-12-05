import test from 'node:test';
import assert from 'node:assert/strict';
import {webcrypto} from 'node:crypto';
import {readAccessFragment,createAccessUrl,passwordError} from '../public/assets/js/account-access.js';
import {HttpProvider} from '../public/assets/js/http-provider.js';
globalThis.crypto??=webcrypto;
const token='a1'.repeat(32);

test('access links keep the secret in the fragment and discard old query data',()=>{
 const url=new URL(createAccessUrl('https://example.test/index.php?previous=secret#main',token));
 assert.equal(url.origin,'https://example.test');
 assert.equal(url.pathname,'/index.php');
 assert.equal(url.search,'');
 assert.equal(url.hash,'#access='+token);
 assert.deepEqual(readAccessFragment(url.hash),{present:true,token});
 assert.deepEqual(readAccessFragment('#main'),{present:false,token:null});
});
test('invalid, duplicate and mixed fragments cannot select an access token',()=>{
 for(const hash of ['#access=', '#access=bad', '#access='+token+'%0A', '#access='+token+'&access='+token, '#access='+token+'&next=https://other.test']){
  assert.deepEqual(readAccessFragment(hash),{present:true,token:null});
 }
 assert.throws(()=>createAccessUrl('javascript:alert(1)',token));
 assert.throws(()=>createAccessUrl('https://example.test','<script>'));
});
test('access links work without URLSearchParams.size and still reject duplicate or mixed entries',()=>{
 const descriptor=Object.getOwnPropertyDescriptor(URLSearchParams.prototype,'size');
 try{
  if(descriptor)assert.equal(Reflect.deleteProperty(URLSearchParams.prototype,'size'),true);
  assert.equal(new URLSearchParams('access='+token).size,undefined);
  assert.deepEqual(readAccessFragment('#access='+token),{present:true,token});
  for(const hash of ['#access='+token+'&access='+token,'#access='+token+'&next=other','#access=bad']){
   assert.deepEqual(readAccessFragment(hash),{present:true,token:null});
  }
  assert.deepEqual(readAccessFragment('#main'),{present:false,token:null});
 }finally{if(descriptor)Object.defineProperty(URLSearchParams.prototype,'size',descriptor);}
});
test('password form accepts Unicode phrases and checks byte limits, nulls and confirmation',()=>{
 assert.equal(passwordError('Приветмир1234','Приветмир1234'),null);
 assert.equal(passwordError('x'.repeat(72),'x'.repeat(72)),null);
 for(const [password,repeat] of [['short','short'],['я'.repeat(37),'я'.repeat(37)],['x'.repeat(11)+'\0','x'.repeat(11)+'\0'],['long-password','different-password']])assert.ok(passwordError(password,repeat));
});
test('access credentials never enter the HTTP retry-key cache, including a network failure',async()=>{
 const original=globalThis.fetch,requests=[];
 globalThis.fetch=async(url,options)=>{
  if(url.endsWith('/auth/session'))return {ok:true,status:200,json:async()=>({data:{csrfToken:'test-csrf'}})};
  requests.push({url,options});
  if(url.endsWith('/auth/access'))throw Error('offline');
  return {ok:true,status:201,json:async()=>({data:{token,expiresAt:'2026-11-24T10:00:00Z',purpose:'activation'}})};
 };
 try{
  const api=new HttpProvider('/api/v1');
  await api.issueAccess('user-id');
  await assert.rejects(api.completeAccess(token,'test-password-123'),{code:'NETWORK_ERROR'});
  assert.equal(api.pendingKeys.size,0);
  assert.equal(requests[0].url,'/api/v1/admin/users/user-id/access');
  for(const {options} of requests){assert.equal(options.headers['Idempotency-Key'],undefined);assert.equal(options.headers['X-CSRF-Token'],'test-csrf');}
  assert.deepEqual(JSON.parse(requests[1].options.body),{token,password:'test-password-123'});
 }finally{globalThis.fetch=original;}
});
test('successful password setup switches to the rotated CSRF token',async()=>{
 const original=globalThis.fetch;
 globalThis.fetch=async url=>({ok:true,status:200,json:async()=>({data:{csrfToken:url.endsWith('/auth/session')?'old-csrf':'new-csrf'}})});
 try{const api=new HttpProvider('/api/v1');await api.completeAccess(token,'test-password-123');assert.equal(api.csrfToken,'new-csrf');assert.equal(api.pendingKeys.size,0);}finally{globalThis.fetch=original;}
});
