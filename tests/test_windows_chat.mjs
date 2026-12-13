/** Проверяет вывод настоящей миниатюры и замещение строки очереди в открытом чате. */
import assert from 'node:assert/strict';
import vm from 'node:vm';
import {readFile} from 'node:fs/promises';

class Element {
  constructor(tag='div',label='') { this.tag=tag; this.textContent=label; this.children=[]; this.style={}; this.scrollTop=0; }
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
const rows=()=>({messages:[{id:'1',role:'user',text:'Снимок экрана',createdAt:1,previews:[preview]},
  ...waiting ? [] : [{id:'2',role:'user',text:'Мой текст',createdAt:2}]],
  pendingInputs:waiting ? [{id:'req',text:'Мой текст',createdAt:2}] : []});
let poll;
const cursors=[];
const posted=[]; const waitingPosts=new Map();
const context=vm.createContext({Option:class extends Element {},crypto:{randomUUID:()=>String(posted.length+1)},document:{createElement:tag=>new Element(tag)},window:{addEventListener(){}},
  setInterval:fn=>{poll=fn;}});
const dom=new vm.SourceTextModule(await readFile(new URL('../web/dom.js',import.meta.url),'utf8'),{context});
context.document.getElementById=element;
await dom.link(()=>{}); await dom.evaluate();
const module=new vm.SourceTextModule(await readFile(new URL('../web/chat.js',import.meta.url),'utf8'),{context});
const libs={'./api.js':{query:(_p,args)=>args},'./dom.js':{$:element,renderEfforts:dom.namespace.renderEfforts,node:(tag,_class,text)=>new Element(tag,text),date:String,
  notice:()=>{},toast:()=>{}},'./jobs.js':{
  start:(_path,body)=>{posted.push(body);return new Promise(resolve=>waitingPosts.set(body.threadId,()=>resolve({id:body.requestId,state:'queued'})));},
  wait:async()=>({accepted:true}),remote:async args=>{cursors.push(args.cursor);if (args.threadId==='t2') return {...rows(),effortChoices:{model:'m',levels:['low','ultra']}};return args.cursor==='w-rev-new' ? {unchanged:true,revision:args.cursor} : {...rows(),revision:waiting?'w-rev-old':'w-rev-new'};}},'./markdown.js':{renderMarkdown:()=>new Element()}};
await module.link(async name=>{
  const values=libs[name];
  return new vm.SyntheticModule(Object.keys(values),function(){for(const [k,v] of Object.entries(values)) this.setExport(k,v);},{context});
});
await module.evaluate();
const chat=module.namespace;
let selected='t';
const caps=['message'];
chat.initialize(()=>({windowsPanel:true,fastHistory:true,threadId:selected,hostId:'w',source:'codex',projects:[],
  host:{online:true,capabilities:caps}}),()=>{});
await chat.open();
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
function send(text) {
  element('message-text').value=text;
  return element('composer').listeners.submit({preventDefault(){}});
}
const first=send('From the first chat');
selected='t2'; caps.push('direct_turns'); await chat.open();
assert.equal(element('send').disabled,false);
assert.equal(element('effort-field').hidden,false);
element('reasoning-effort').value='ultra';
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
console.log('Thumbnails, queue receipts, independent concurrent submissions and effort selection passed');
