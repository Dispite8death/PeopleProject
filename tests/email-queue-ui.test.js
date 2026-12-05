import test from 'node:test';
import assert from 'node:assert/strict';
import {EmailQueueManager,emailItemActions,emailDelay,renderQueueItem,emailDeliveryReason} from '../public/assets/js/email-queue-ui.js';
import {HttpProvider} from '../public/assets/js/http-provider.js';

const now='2026-12-05T03:00:00Z';
const pending={id:'mail-1',state:'pending',attempts:0,availableAt:now,createdAt:now,sentAt:null,lastError:null,version:'v1',recipient:{id:'user-1',name:'Студент',email:'student@example.test',currentEmail:'student@example.test',active:true,channel:'email'},notification:{id:'notice-1',title:'Приглашение',text:'Вас пригласили на мероприятие.',requestId:'request-1'},allowedActions:['reschedule','cancel'],blockedReason:null};
const ui=()=>new EmailQueueManager({getApi:()=>({}),paint:()=>{},isActive:()=>false});

test('actions require server permission and a safe state; sent/sending/uncertain are never retried',()=>{
 assert.deepEqual(emailItemActions(pending),['reschedule','cancel']);
 assert.deepEqual(emailItemActions({...pending,state:'failed',allowedActions:['retry','cancel','reschedule']}),['retry','cancel']);
 assert.deepEqual(emailItemActions({...pending,state:'failed',allowedActions:['cancel']}),['cancel']);
 for(const state of ['sent','sending','cancelled','uncertain','unknown'])assert.deepEqual(emailItemActions({...pending,state,allowedActions:['retry','cancel','reschedule']}),[]);
 assert.deepEqual(emailItemActions({...pending,allowedActions:undefined}),[]);
});

test('rescheduling converts Magadan to UTC and rejects past, malformed and over-30-day values',()=>{
 assert.equal(emailDelay('2026-12-05T14:05',now),'2026-12-05T03:05:00.000Z');
 assert.throws(()=>emailDelay('2026-12-05T14:00',now),/будущем/);
 assert.throws(()=>emailDelay('2026-12-05T13:00',now),/будущем/);
 assert.throws(()=>emailDelay('2027-01-05T15:00',now),/30 дней/);
 assert.throws(()=>emailDelay('2026-02-30T15:00',now),/действительную/);
 assert.throws(()=>emailDelay('2026-12-05T25:00',now),/действительную/);
 assert.throws(()=>emailDelay('bad',now),/дату и время/);
 assert.throws(()=>emailDelay('2026-12-05T14:05','bad'),/время сервера/);
});

test('uncertain delivery explains duplicate risk and exposes no action even with stale permissions',()=>{
 const html=renderQueueItem({...pending,state:'uncertain',allowedActions:['retry','cancel','reschedule']});
 assert(html.includes('Доставка не подтверждена'));assert(html.includes('мог уже принять письмо'));assert(html.includes('не получил дубликат'));
 assert(!html.includes('data-email-queue-action="retry"'));assert(!html.includes('data-email-queue-action="cancel"'));assert(!html.includes('data-email-queue-action="reschedule"'));
});

test('queue body, addresses, errors and notification titles render as escaped readonly text',()=>{
 const attack='<img src=x onerror="alert(1)">',item={...pending,lastError:attack,blockedReason:attack,recipient:{...pending.recipient,name:attack,email:attack,currentEmail:attack},notification:{...pending.notification,title:attack,text:attack}};
 const html=renderQueueItem(item,{expanded:true,details:item});
 assert(!html.includes('<img'));assert(html.includes('&lt;img'));assert(html.includes('email-queue-body'));assert(html.includes('произвольно изменить их нельзя'));assert(!html.includes('<input'));assert(!html.includes('<textarea'));assert(html.includes('aria-expanded="true"'));
});

test('failed retry button is absent unless backend explicitly marks retry safe',()=>{
 const unsafe=renderQueueItem({...pending,state:'failed',allowedActions:['cancel'],blockedReason:'Повторная отправка небезопасна.'});
 assert(!unsafe.includes('data-email-queue-action="retry"'));assert(unsafe.includes('Повторная отправка небезопасна.'));
 const safe=renderQueueItem({...pending,state:'failed',allowedActions:['cancel','retry']});assert(safe.includes('Повторить один раз'));
});

test('delivery reasons are readable and diagnostic codes appear only in expanded details',()=>{
 assert.equal(emailDeliveryReason('SMTP_AUTH_FAILED'),'Почтовый сервис не принял данные входа');
 assert.equal(emailDeliveryReason('ADMIN_CANCELLED'),'Отменено администратором');
 assert.equal(emailDeliveryReason('NOTIFICATION_OBSOLETE'),'Уведомление устарело');
 assert.equal(emailDeliveryReason('SMTP_DELIVERY_UNCERTAIN'),'Исход отправки неизвестен');
 assert.equal(emailDeliveryReason('UNRECOGNIZED_CODE'),'Причину нужно уточнить');
 assert.equal(emailDeliveryReason('__proto__'),'Причину нужно уточнить');
 const item={...pending,state:'cancelled',lastError:'ADMIN_CANCELLED',allowedActions:[]};
 const collapsed=renderQueueItem(item);assert(collapsed.includes('Причина: Отменено администратором'));assert(!collapsed.includes('ADMIN_CANCELLED'));assert(!collapsed.includes('Последняя ошибка'));
 const expanded=renderQueueItem(item,{expanded:true});assert(expanded.includes('Диагностический код'));assert(expanded.includes('<code>ADMIN_CANCELLED</code>'));
 const unknown=renderQueueItem({...item,lastError:'UNRECOGNIZED_CODE'});assert(unknown.includes('Причину нужно уточнить'));assert(!unknown.includes('UNRECOGNIZED_CODE'));
});

test('queue provider uses encoded GET filters/detail and PATCH with exact expected version',async()=>{
 const provider=new HttpProvider('/api/v1'),calls=[];provider.call=async(...args)=>{calls.push(args);return {};};
 await provider.getEmailQueue({state:'failed',search:'почта + test@example.test',page:2,perPage:25});await provider.getEmailQueueItem('id/unsafe?');await provider.updateEmailQueueItem('mail-1',{action:'retry',expectedVersion:'v1'});
 assert.match(calls[0][0],/state=failed/);assert.match(calls[0][0],/page=2/);assert.match(calls[0][0],/perPage=25/);assert.equal(calls[0][1],undefined);assert.equal(calls[1][0],'/admin/notifications/email-queue/id%2Funsafe%3F');
 assert.deepEqual(calls[2],['/admin/notifications/email-queue/mail-1','PATCH',{action:'retry',expectedVersion:'v1'}]);
});

test('load fetches quota and respects pagination without client-side slicing or changing addresses',async()=>{
 const manager=ui(),calls=[];
 manager.getApi=()=>({getEmailQueue:async filters=>{calls.push(filters);return {items:[pending],pagination:{page:2,pages:3,perPage:25,total:60},counts:{pending:40,sent:20},serverTime:now};},getNotificationQuota:async()=>({used:300,limit:300,remaining:0,pending:40,deferred:40,windowHours:24,nextAvailableAt:'2026-12-05T04:00:00Z'})});
 await manager.load({state:'pending',search:'student',page:2,perPage:100});assert.equal(calls[0].perPage,25);assert.equal(manager.data.items[0].recipient.email,'student@example.test');
 const html=manager.render();assert(html.includes('Страница 2 из 3'));assert(html.includes('Найдено писем: 60'));assert(html.includes('Отложено из-за лимита'));assert(html.includes('300'));assert(html.includes('Общий лимит отправок'));assert(html.includes('name="search"'));
});
