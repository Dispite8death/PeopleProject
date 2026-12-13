/** Проверяет выбор проекта и автоматическое обновление списка без сброса активного разговора. */
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import vm from 'node:vm';

class Element {
  constructor(text='',value='') { this.textContent=text; this.value=value; this.children=[]; this.handlers={}; this.dataset={}; }
  replaceChildren(...items) { this.children=items; this.value=items[0]?.value || ''; }
  append(...items) { this.children.push(...items); if (!this.value) this.value=this.children[0]?.value || ''; }
  addEventListener(type,fn) { this.handlers[type]=fn; }
  querySelector() { return this.children[1]; }
}
const elements = new Map();
function element(id) { if (!elements.has(id)) elements.set(id,new Element()); return elements.get(id); }
element('source-select').append(new Element('Codex','codex'),new Element('ChatGPT','chatgpt'));
let interval, windows=true, listing=0, clears=0;
const projects=[{id:'all-windows',name:'Все'},{id:'p',name:'Проект'}];
const cards=[{id:'one',title:'Открытый',projectId:'p'}];
const api={api:async()=>({hosts:[{id:'pc',name:'PC',online:true,capabilities:[]}]}),query:(path,args)=>({path,args})};
const jobs={scopeHost:()=>{},remote:async({path,args})=>{
  if (path==='/api/projects') return {projects:[...projects],windowsPanel:windows,newThreadSupported:false,
    ...(windows ? {threadIndex:{threads:[...cards],nextCursor:null},fastHistory:true} : {})};
  assert.equal(path,'/api/threads'); listing++;
  return {threads:cards.filter(c=>args.projectId==='all-windows'||args.projectId===c.projectId),nextCursor:null};
}};
const dom={$:element,node:(_tag,_class,text)=>new Element(text),date:String,notice:()=>{},
  action:(_text,fn)=>Object.assign(new Element(),{click:fn})};
const chat={clear:()=>clears++,open:async()=>{},hostChanged:()=>{},initialize:()=>{},attach:()=>{}};
const libs={'./api.js':api,'./dom.js':dom,'./jobs.js':jobs,'./chat.js':chat,
  './files.js':{initialize:()=>{}},'./projects.js':{initialize:()=>{}}};
const context=vm.createContext({Option:Element,window:{dispatchEvent(){}},Event,document:{hidden:false},
  setInterval:cb=>{interval=cb;}});
const module=new vm.SourceTextModule(await readFile(new URL('../web/navigation.js',import.meta.url),'utf8'),{context});
await module.link(async name=>{
  const values=libs[name];
  return new vm.SyntheticModule(Object.keys(values),function(){for(const [k,v] of Object.entries(values)) this.setExport(k,v);},{context});
});
await module.evaluate();
const nav=module.namespace;
await nav.initialize();
assert.equal(element('app').dataset.windowsPanel,'true');
element('project-select').value='p';
element('project-select').handlers.change();
await new Promise(resolve=>setImmediate(resolve));
await element('thread-list').children[0].click();
const before=clears;
cards.push({id:'two',title:'Второй',projectId:'p'});
projects.push({id:'next',name:'Новый'});
interval();
await new Promise(resolve=>setImmediate(resolve));
assert.equal(nav.context().projectId,'p');
assert.equal(nav.context().threadId,'one');
assert.equal(nav.context().threads.length,2);
assert.equal(listing,0,'Initial list and project filters use the bundled index');
assert.equal(element('project-select').children.length,3);
assert.equal(clears,before);
windows=false;
await nav.initialize();
assert.equal(element('app').dataset.windowsPanel,undefined);
const calls=listing;
interval();
await new Promise(resolve=>setImmediate(resolve));
assert.equal(listing,calls);
console.log('Windows lists refreshed, selection retained, Linux polling unchanged');
