/** Проверяет вывод настоящей миниатюры и замещение строки очереди в открытом чате. */
import assert from 'node:assert/strict';
import vm from 'node:vm';
import {readFile} from 'node:fs/promises';

class Element {
  constructor(tag='div',label='') { this.tag=tag; this.textContent=label; this.children=[]; this.style={}; this.scrollTop=0; }
  setAttribute(name,value) { this[name]=value; }
  append(...items) { this.children.push(...items); }
  replaceChildren(...items) { this.children=items; }
  addEventListener(name,fn) { (this.listeners ||= {})[name]=fn; }
}
const ids=new Map();
function element(id) {
  if(!ids.has(id)) ids.set(id,new Element());
  return ids.get(id);
}
const preview={id:'shot',jpeg:'/9j/AAAA'};
let waiting=true;
let online=true;
let failRead=false;
let allowOther=true;
let slowResolve;
let source='codex';
const rows=()=>({messages:[{id:'1',role:'user',text:'Снимок экрана',createdAt:1,previews:[preview]},
  ...waiting ? [] : [{id:'2',role:'user',text:'Мой текст',createdAt:2}]],
  pendingInputs:waiting ? [{id:'req',text:'Мой текст',createdAt:2}] : []});
let poll,activePoll;
const cursors=[];
const posted=[]; const waitingPosts=new Map();
const context=vm.createContext({Option:class extends Element {},crypto:{randomUUID:()=>String(posted.length+1)},document:{createElement:tag=>new Element(tag)},window:{addEventListener(){}},
  setInterval:(fn,ms)=>{if(ms===3000) activePoll=fn; else poll=fn;}});
const dom=new vm.SourceTextModule(await readFile(new URL('../web/dom.js',import.meta.url),'utf8'),{context});
context.document.getElementById=element;
await dom.link(()=>{}); await dom.evaluate();
const module=new vm.SourceTextModule(await readFile(new URL('../web/chat.js',import.meta.url),'utf8'),{context});
const libs={'./api.js':{query:(_p,args)=>args},'./dom.js':{$:element,...dom.namespace,node:(tag,_class,text)=>new Element(tag,text),date:String,
  notice:()=>{},toast:()=>{}},'./jobs.js':{
  start:(_path,body)=>{posted.push(body);return new Promise(resolve=>waitingPosts.set(body.threadId,()=>resolve({id:body.requestId,state:'queued'})));},
  wait:async()=>({accepted:true}),
  remote:async args=>{
    cursors.push(args.cursor);
    if (failRead) throw new Error('failed');
    if (args.threadId==='slow') return new Promise(resolve=>{slowResolve=resolve;});
    if (args.threadId==='t2') return {...rows(),savedMode:{model:'m',effort:'ultra'},effortChoices:{model:'m',levels:['low','ultra']}};
    if (args.threadId==='empty') return rows();
    if (args.threadId==='custom') return {...rows(),thread:{status:'active'},savedMode:{model:'alpha',effort:'high'},modelChoices:[
      {model:'alpha',levels:['medium','high'],default:'medium'},
      ...allowOther?[{model:'beta',levels:['low','max','ultra'],default:'low'}]:[]
    ]};
    if (args.cursor==='w-rev-new') return {unchanged:true,revision:args.cursor};
    return {...rows(),savedMode:{model:'gpt-6.3-astra',effort:waiting?'low':'xhigh'},revision:waiting?'w-rev-old':'w-rev-new'};
  }},'./markdown.js':{renderMarkdown:()=>new Element()}};
await module.link(async name=>{
  const values=libs[name];
  return new vm.SyntheticModule(Object.keys(values),function(){for(const [k,v] of Object.entries(values)) this.setExport(k,v);},{context});
});
await module.evaluate();
const chat=module.namespace;
let selected='t';
let linuxPanel=false;
const caps=['message'];
chat.initialize(()=>({windowsPanel:true,linuxPanel,fastHistory:true,threadId:selected,hostId:'w',source,projects:[],
  host:{online,capabilities:caps}}),()=>{});
const mode=()=>element('chat-mode').textContent;
const firstOpen=chat.open();
assert.match(mode(),/Проверяем/);
await firstOpen;
assert.match(mode(),/Низкое/);
function descendants(node) { return [node,...node.children.flatMap(descendants)]; }
const tree=()=>descendants(element('messages'));
assert.equal(tree().find(n=>n.tag==='img')?.src,'data:image/jpeg;base64,'+preview.jpeg);
assert.ok(tree().some(n=>n.textContent==='Вы · передано в очередь Codex'));
waiting=false;
poll();
await new Promise(resolve=>setImmediate(resolve));
assert.equal(tree().filter(n=>n.textContent==='Мой текст').length,1);
assert.ok(!tree().some(n=>n.textContent==='Вы · передано в очередь Codex'));
await chat.open();
assert.ok(tree().some(n=>n.textContent==='Мой текст'));
assert.deepEqual(cursors,['w-text','w-rev-old','w-rev-new']);
assert.equal(element('effort-field').hidden,true);
assert.equal(mode(),'Сохранено в Codex · GPT-6.3 Astra · Очень высокое');
function send(text) {
  element('message-text').value=text;
  return element('composer').listeners.submit({preventDefault(){}});
}
const first=send('From the first chat');
selected='t2'; caps.push('direct_turns');
const next=chat.open();
assert.match(mode(),/Проверяем/);
await next;
assert.match(mode(),/m · Ultra$/);
assert.equal(element('send').disabled,false);
assert.equal(element('effort-field').hidden,false);
element('reasoning-effort').value='ultra';
element('reasoning-effort').onchange();
const second=send('From the second chat');
await send('double click');
assert.equal(posted.length,2);
assert.deepEqual(posted.map(p=>[p.threadId,p.text,p.reasoning?.effort]),[
  ['t','From the first chat',undefined],['t2','From the second chat','ultra']]);
waitingPosts.get('t')(); await first;
assert.equal(element('message-text').disabled,true);
assert.equal(element('message-text').value,'double click');
waitingPosts.get('t2')(); await second;
selected='t'; await chat.open();
assert.equal(element('message-text').value,'');
assert.match(mode(),/Очень высокое/);
selected='slow';
const slow=chat.open();
selected='empty'; await chat.open();
assert.match(mode(),/неизвестен/);
slowResolve({...rows(),savedMode:{model:'stale',effort:'ultra'}});
await slow;
assert.match(mode(),/неизвестен/);
selected='t'; await chat.open();
assert.match(mode(),/Очень высокое/);
online=false; chat.hostChanged();
assert.match(mode(),/ПК не на связи/);
online=true; failRead=true;
await element('refresh-thread').listeners.click();
assert.match(mode(),/неизвестен/);
failRead=false;
await element('refresh-thread').listeners.click();
assert.match(mode(),/Очень высокое/);
caps.splice(1,1,'model_choice');
selected='custom'; await chat.open();
const model=element('reasoning-model'), effort=element('reasoning-effort');
assert.equal(model.value,'');
assert.equal(effort.value,'');
model.value='beta'; model.onchange();
assert.equal(effort.value,'low');
assert.equal(effort.children.length,3);
effort.value='max'; effort.onchange();
selected='t'; await chat.open();
assert.equal(element('effort-field').hidden,true);
selected='custom'; await chat.open();
assert.equal(model.value,'beta');
assert.equal(effort.value,'max');
allowOther=false;
await element('refresh-thread').listeners.click();
await send('never downgrade');
assert.equal(posted.length,2);
allowOther=true;
await element('refresh-thread').listeners.click();
const custom=send('explicit choice');
assert.equal(posted[2].reasoning.model,'beta');
assert.equal(posted[2].reasoning.effort,'max');
waitingPosts.get('custom')(); await custom;
model.value=''; model.onchange();
assert.equal(effort.value,'');
const ordinary=send('ordinary');
assert.equal(posted[3].reasoning,undefined);
waitingPosts.get('custom')(); await ordinary;
source='chatgpt'; await chat.open();
assert.equal(element('chat-mode').hidden,true);
linuxPanel=true; caps.push('uploads'); await chat.open();
assert.equal(element('attachment-input').disabled,true);
source='codex'; await chat.open();
assert.equal(element('attachment-input').disabled,false);
assert.match(element('composer-hint').textContent,/фоновый чат/);
assert.doesNotMatch(element('composer-hint').textContent,/очеред/);
const before=cursors.length;
poll();
assert.equal(cursors.length,before);
activePoll();
await new Promise(resolve=>setImmediate(resolve));
assert.equal(cursors.length,before+1);
model.value='beta'; model.onchange();
chat.attach([{id:'synthetic',name:'sample'}]);
await send('do not drop selected model');
assert.equal(posted.length,4);
chat.clear();
assert.equal(mode(),'');
console.log('Thumbnails, queue receipts, concurrent submissions, effort and saved mode checks passed');
