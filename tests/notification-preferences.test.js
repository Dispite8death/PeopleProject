import {webcrypto} from 'node:crypto';
globalThis.crypto ??= webcrypto;
import test from 'node:test';
import assert from 'node:assert/strict';
import {HttpProvider} from '../public/assets/js/http-provider.js';

test('настройка канала относится к текущему профилю и использует CSRF и идемпотентность',async()=>{
 const original=globalThis.fetch,calls=[];
 globalThis.fetch=async(url,options)=>{
  if(url.endsWith('/auth/session'))return {ok:true,status:200,json:async()=>({data:{csrfToken:'csrf'}})};
  calls.push({url,options});
  return {ok:true,status:200,json:async()=>({data:{channel:options.body?JSON.parse(options.body).channel:'email',email:'user@example.test',emailAvailable:false,maxLinked:false,maxAvailable:false}})};
 };
 try{
  const api=new HttpProvider('/api/v1/');
  assert.equal((await api.getNotificationDelivery()).channel,'email');
  assert.equal((await api.setNotificationChannel('none')).channel,'none');
  assert.equal(calls[0].url,'/api/v1/profile/notifications');
  assert.equal(calls[0].options.method,'GET');
  assert.equal(calls[0].options.body,undefined);
  assert.equal(calls[1].url,'/api/v1/profile/notifications');
  assert.equal(calls[1].options.method,'POST');
  assert.deepEqual(JSON.parse(calls[1].options.body),{channel:'none'});
  assert.equal(calls[1].options.headers['X-CSRF-Token'],'csrf');
  assert.ok(calls[1].options.headers['Idempotency-Key']);
 }finally{globalThis.fetch=original;}
});
