import test from 'node:test';
import assert from 'node:assert/strict';
import {organizerSummary,reportCounts,renderCompactGroupDecisions,renderReportOverview,renderGroupsReport,renderResponsesReport,renderAnalytics} from '../public/assets/js/reports-ui.js';
import {HttpProvider} from '../public/assets/js/http-provider.js';

const summary={groups:{total:3,pending:1,approved:1,rejected:1},students:{total:4,accepted:2,declined:1,pending:1},capacity:{limit:3,accepted:2,remaining:1,full:false}};
const request={id:'r1',title:'Набор на выставку',type:'event',lifecycle:'active',status:'open',startsAt:'2026-12-01T00:00:00Z',endsAt:'2026-12-01T02:00:00Z',limit:3};
const detail=()=>({request:{...request},summary:structuredClone(summary),approvals:[],responses:[]});
const thresholds={minResponses:3,positiveAcceptanceRate:.7,highDeclineRate:.5,staleAfterHours:48,pendingApprovalMajority:.5,ageSignalsActiveOnly:true,maxItems:5};
const analytics=()=>({filters:{lifecycle:'all',type:'all',from:null,to:null,page:1,perPage:25},summary:{requests:{total:42,active:20,completed:15,cancelled:7},groups:summary.groups,students:summary.students},items:[{request,author:{id:'a1',name:'Автор'},summary}],pagination:{page:1,perPage:25,total:42,pages:2},insights:{successful:[],attention:[],totals:{successful:0,attention:0},thresholds,note:'Небольшая выборка.'}});

test('organizer totals count active main participants and reserves separately across all own requests',()=>{
 const requests=[
  {lifecycle:'active',status:'full',participantCount:2,reservedCount:3},
  {lifecycle:'active',status:'refill',participantCount:1,reservedCount:0},
  {lifecycle:'active',status:'awaiting_approvals',participantCount:0},
  {lifecycle:'completed',status:'completed',participantCount:8,reservedCount:4},
  {lifecycle:'cancelled',status:'cancelled',participantCount:7,reservedCount:2},
 ];
 assert.deepEqual(organizerSummary(requests),{active:3,open:1,awaitingApprovals:1,accepted:3,reserved:3});
 assert.deepEqual(organizerSummary([]),{active:0,open:0,awaitingApprovals:0,accepted:0,reserved:0});
});

test('reserve is a separate author report category with FIFO positions and is not counted as main acceptance',()=>{
 const value=detail();value.summary.students={total:4,accepted:1,reserved:2,declined:0,pending:1};
 value.responses=[{userId:'late',name:'Поздний участник',groupId:'g1',response:'reserved',reservationPosition:2},
  {userId:'early',name:'Первый участник',groupId:'g1',response:'reserved',reservationPosition:1},
  {userId:'main',name:'Основной участник',groupId:'g1',response:'accepted',reservationPosition:null}];
 const overview=renderReportOverview(value),reserved=renderResponsesReport(value,[],{status:'reserved'});
 assert.equal(reportCounts(value).students.accepted,1);assert.equal(reportCounts(value).students.reserved,2);
 assert.match(overview,/report-kpi reserved/);assert.match(reserved,/место в очереди 1/);assert.match(reserved,/место в очереди 2/);
 assert(reserved.indexOf('Первый участник')<reserved.indexOf('Поздний участник'));
 assert.doesNotMatch(reserved,/Основной участник/);
 const data=analytics();data.summary.students=value.summary.students;data.items[0].summary=structuredClone(value.summary);
 assert.match(renderAnalytics(data),/В резерве: 2/);
});

test('compact group decision counts label each actual status and do not guess absent counts',()=>{
 const html=renderCompactGroupDecisions({lifecycle:'active',groupDecisionCounts:{pending:3,approved:2,rejected:1}});
 assert.match(html,/<strong>3<\/strong><small>Ожидают/);assert.match(html,/<strong>2<\/strong><small>Разрешили/);assert.match(html,/<strong>1<\/strong><small>Отклонили/);
 const fallback=renderCompactGroupDecisions({approvalsCount:2,groupsCount:7});
 assert.match(fallback,/разрешили 2 из 7/);assert.doesNotMatch(fallback,/<strong>0|Ожидают|Отклонили/);
});

test('closed reports present pending records as history while active and mixed summaries retain their meaning',()=>{
 for(const lifecycle of ['completed','cancelled']){
  const value=detail();value.request.lifecycle=lifecycle;value.approvals=[{groupId:'g1',decision:'pending'}];value.responses=[{groupId:'g1',name:'Алиса',response:'pending'}];
  const overview=renderReportOverview(value),groups=renderGroupsReport(value),students=renderResponsesReport(value);
  for(const html of [overview,groups,students]){assert.match(html,/Заявка закрыта; ответы сохранены для истории/);assert.doesNotMatch(html,/Ожидают/);}
  assert.match(overview,/Без решения/);assert.match(overview,/Без ответа/);assert.match(groups,/Решение не принято/);
  assert.deepEqual(reportCounts(value),{groups:summary.groups,students:summary.students},'labels do not change the counts');
  assert.match(renderCompactGroupDecisions({lifecycle,groupDecisionCounts:{pending:3,approved:2,rejected:1}}),/<strong>3<\/strong><small>Без решения/);
  value.responses=[];assert.doesNotMatch(renderResponsesReport(value),/Здесь появятся/,'closed reports do not promise future invitations');
 }
 const active=detail();assert.match(renderReportOverview(active),/Ожидают решения/);assert.match(renderResponsesReport(active),/Ожидают ответа/);
 const data=analytics(),mixed=renderAnalytics(data),aggregate=mixed.slice(mixed.indexOf('report-aggregate'),mixed.indexOf('id="analytics-requests"'));
 assert.match(aggregate,/Без решения/);assert.match(aggregate,/Без ответа/);assert.doesNotMatch(aggregate,/Ожидают/);
 assert.match(aggregate,/В резерве/);assert.doesNotMatch(aggregate,/Остались в резерве/);
 data.filters.lifecycle='active';const filtered=renderAnalytics(data),activeAggregate=filtered.slice(filtered.indexOf('report-aggregate'),filtered.indexOf('id="analytics-requests"'));
 assert.match(activeAggregate,/Ожидают решения/);assert.match(activeAggregate,/Ожидают ответа/);
 for(const lifecycle of ['completed','cancelled']){
  data.filters.lifecycle=lifecycle;const closed=renderAnalytics(data),closedAggregate=closed.slice(closed.indexOf('report-aggregate'),closed.indexOf('id="analytics-requests"'));
  assert.match(closedAggregate,/Остались в резерве/);assert.doesNotMatch(closedAggregate,/Ожидают/);
 }
});

test('author overview uses the supplied complete summary and keeps decisions separate from answers',()=>{
 const value=detail();
 assert.deepEqual(reportCounts(value),{groups:summary.groups,students:summary.students});
 const html=renderReportOverview(value);
 assert.match(html,/Согласования групп/);assert.match(html,/Ответы студентов/);
 assert.match(html,/Подтверждено 2 из 3 мест\. Свободно: 1/);
 assert.doesNotMatch(html,/NaN|Infinity/);
 assert.doesNotMatch(html,/\sstyle=/,'CSP disallows style attributes in generated report HTML');
 const progress=[...html.matchAll(/data-progress="([^"]+)"/g)].map(match=>Number(match[1]));
 assert.ok(progress.length>0&&progress.every(value=>Number.isFinite(value)&&value>=0&&value<=100),'paint receives numeric widths for each populated segment');
});

test('demo fallback derives only known statuses without invalid zero percentages',()=>{
 const value={request:{limit:null},approvals:[{decision:'pending'},{decision:'rejected'}],responses:[]};
 assert.deepEqual(reportCounts(value).groups,{total:2,pending:1,approved:0,rejected:1});
 const html=renderReportOverview(value);
 assert.match(html,/Лимит участников не установлен/);assert.doesNotMatch(html,/NaN|Infinity/);
});

test('group report shows current responsibility and historical decision independently',()=>{
 const value=detail();value.approvals=[{groupId:'g1',groupName:'ИВТ',decision:'approved',responsibleName:'Новый куратор',responsibleRole:'curator',decidedByName:'Прежний староста',decidedRole:'leader',decidedAt:null}];
 const html=renderGroupsReport(value);
 assert.match(html,/Новый куратор/);assert.match(html,/Прежний староста/);assert.match(html,/Староста/);assert.match(html,/Дата не зафиксирована/);
 assert.doesNotMatch(html,/<table/);
});

test('student filters combine group, response and case-insensitive search without revealing reasons',()=>{
 const value=detail();value.approvals=[{groupId:'g1',groupName:'Первая'},{groupId:'g2',groupName:'Вторая'}];
 value.responses=[{name:'Алиса',groupId:'g1',response:'accepted'},{name:'Борис',groupId:'g1',response:'declined',reason:'PRIVATE REASON'},{name:'Алиса другая',groupId:'g2',response:'accepted'}];
 const html=renderResponsesReport(value,[],{group:'g1',status:'accepted',search:'АЛИС'});
 assert.match(html,/Алиса/);assert.doesNotMatch(html,/Алиса другая|Борис|PRIVATE REASON/);
 assert.doesNotMatch(html,/<table/);
});

test('untrusted report names and titles are escaped in text and attributes',()=>{
 const value=detail();value.approvals=[{groupId:'g1',groupName:'<script>group</script>',decision:'pending',responsibleName:'<img src=x>'}];
 const html=renderGroupsReport(value);
 assert.match(html,/&lt;script&gt;group/);assert.match(html,/&lt;img src=x&gt;/);assert.doesNotMatch(html,/<script>|<img/);
 const data=analytics();data.items[0]={...data.items[0],request:{...request,title:'<img onerror=x>',id:'" onclick="bad'}};
 assert.doesNotMatch(renderAnalytics(data),/<img|data-id="" onclick=/);
});

test('admin totals and insights are not recomputed from a single visible card',()=>{
 const data=analytics();data.insights.successful=[{request,author:{name:'Автор'},summary:{...summary,students:{...summary.students,reserved:4}},metrics:{responded:3,acceptanceRate:2/3},reasons:[{code:'capacity_full',text:'Проверяемый факт набора'}]}];data.insights.totals.successful=8;
 const html=renderAnalytics(data);
 assert.match(html,/Найдено: <strong>42<\/strong>/);assert.match(html,/Страница 1 из 2/);assert.match(html,/Показаны 1 из 8/);assert.match(html,/Проверяемый факт набора/);assert.match(html,/Как рассчитываются признаки/);
 assert.match(html,/Согласий: <strong>2<\/strong> · В резерве: <strong>4<\/strong> · Согласий и отказов: <strong>3<\/strong>/);
 assert.match(html,/Резерв и ожидание ответа учитываются отдельно/);
 assert.doesNotMatch(html,/<table/);
 assert.doesNotMatch(html,/\sstyle=/,'analytics shares the CSP-compatible progress renderer');
});

test('empty and failed analytics states explain the next action',()=>{
 const data=analytics();data.items=[];data.pagination={page:1,perPage:25,total:0,pages:0};
 assert.match(renderAnalytics(data),/По этим фильтрам заявок нет/);
 assert.match(renderAnalytics(null,{error:{message:'Нет соединения'}}),/Повторить загрузку/);
 assert.match(renderAnalytics(null,{loading:true}),/Собираем отчёт/);
 const controls=html=>[...html.match(/<form id="analytics-filter-form"[\s\S]*?<\/form>/)[0].matchAll(/<(?:input|select|button)\b[^>]*>/g)].map(match=>match[0]);
 const filters={from:'2031-05-01',to:'2031-06-01'};
 const loading=renderAnalytics(null,{loading:true,filters});
 assert.equal(controls(loading).length,6);
 assert.ok(controls(loading).every(control=>/\sdisabled(?:\s|>|=)/.test(control)),'loading cannot accept edits that the first response would overwrite');
 for(const html of [renderAnalytics(data),renderAnalytics(null,{error:{message:'Нет соединения'},filters})]){
  assert.ok(controls(html).every(control=>!/\sdisabled(?:\s|>|=)/.test(control)),'ready and failed filters remain editable');
 }
 assert.match(loading,/name="from" value="2031-05-01"/);
 assert.match(renderAnalytics(null,{error:{message:'Нет соединения'},filters}),/name="to" value="2031-06-01"/);
});

test('analytics adapter whitelists query filters and encodes the readonly report id',async()=>{
 const saved=globalThis.fetch,urls=[];
 globalThis.fetch=async(url,options)=>{urls.push(String(url));assert.equal(options.method,'GET');return {ok:true,status:200,json:async()=>({data:{}})};};
 try{
  const api=new HttpProvider('/api/v1/');
  await api.getAnalytics({lifecycle:'active',type:'event',from:'2026-12-01',to:null,page:2,perPage:25,authorId:'do-not-send'});
  await api.getAnalyticsRequest('id/with space');
  const query=new URL(urls[0],'http://localhost').searchParams;
  assert.equal(query.get('lifecycle'),'active');assert.equal(query.get('page'),'2');assert.equal(query.has('to'),false);assert.equal(query.has('authorId'),false);
  assert.equal(urls[1],'/api/v1/admin/analytics/requests/id%2Fwith%20space');
 }finally{globalThis.fetch=saved;}
});
