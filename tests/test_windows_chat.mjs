/** Проверяет вывод настоящей миниатюры и замещение строки очереди в открытом чате. */
import assert from 'node:assert/strict';
import vm from 'node:vm';
import {readFile} from 'node:fs/promises';

class Element {
  constructor(tag='div',label='') { this.tag=tag; this.textContent=label; this.children=[]; this.style={}; this.scrollTop=0; }
  append(...items) { this.children.push(...items); }
  replaceChildren(...items) { this.children=items; }
  addEventListener() {}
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
const context=vm.createContext({document:{createElement:tag=>new Element(tag)},window:{addEventListener(){}},
  setInterval:fn=>{poll=fn;}});
const module=new vm.SourceTextModule(await readFile(new URL('../web/chat.js',import.meta.url),'utf8'),{context});
const libs={'./api.js':{query:(_p,args)=>args},'./dom.js':{$:element,node:(tag,_class,text)=>new Element(tag,text),date:String,
  notice:()=>{},toast:()=>{}},'./jobs.js':{remote:async args=>{cursors.push(args.cursor);return args.cursor==='w-rev-new' ? {unchanged:true,revision:args.cursor} : {...rows(),revision:waiting?'w-rev-old':'w-rev-new'};}},'./markdown.js':{renderMarkdown:()=>new Element()}};
await module.link(async name=>{
  const values=libs[name];
  return new vm.SyntheticModule(Object.keys(values),function(){for(const [k,v] of Object.entries(values)) this.setExport(k,v);},{context});
});
await module.evaluate();
const chat=module.namespace;
chat.initialize(()=>({windowsPanel:true,fastHistory:true,threadId:'t',hostId:'w',source:'codex',projects:[],
  host:{online:true,capabilities:['message']}}),()=>{});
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
console.log('Windows chat renders the thumbnail and reconciles the queued message');
