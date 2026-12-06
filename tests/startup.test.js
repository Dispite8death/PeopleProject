import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';

const source=readFileSync(new URL('../public/assets/js/startup.js',import.meta.url),'utf8');

class Target {
 constructor(){this.listeners=new Map();}
 addEventListener(type,listener){if(!this.listeners.has(type))this.listeners.set(type,new Set());this.listeners.get(type).add(listener);}
 removeEventListener(type,listener){this.listeners.get(type)?.delete(listener);}
 fire(type,event={}){for(const listener of [...(this.listeners.get(type)||[])])listener(event);}
 count(type){return this.listeners.get(type)?.size||0;}
}

class Element extends Target {
 constructor(tag){super();this.tagName=tag.toUpperCase();this.children=[];this.attributes=new Map();this.className='';this.ownText='';}
 setAttribute(name,value){this.attributes.set(name,String(value));}
 getAttribute(name){return this.attributes.get(name)??null;}
 removeAttribute(name){this.attributes.delete(name);}
 appendChild(child){this.children.push(child);return child;}
 removeChild(child){const index=this.children.indexOf(child);assert.notEqual(index,-1);this.children.splice(index,1);return child;}
 get firstChild(){return this.children[0]||null;}
 set textContent(value){this.ownText=String(value);this.children=[];}
 get textContent(){return this.ownText+this.children.map(child=>child.textContent).join('');}
 querySelector(selector){
  assert.equal(selector,'.initial-loading[aria-busy="true"]');
  const find=element=>element.children.find(child=>child.className.split(' ').includes('initial-loading')&&child.getAttribute('aria-busy')==='true')||element.children.map(find).find(Boolean)||null;
  return find(this);
 }
}

function harness(asset='/assets/js/app.js?v=20261125'){
 const app=new Element('div'),spinner=new Element('main');spinner.className='initial-loading';spinner.setAttribute('aria-busy','true');spinner.textContent='Готовим ваше рабочее пространство…';app.appendChild(spinner);
 const document=new Target();document.head=new Element('head');document.body=new Element('body');document.currentScript=new Element('script');
 if(asset!==null)document.currentScript.setAttribute('data-app-src',asset);
 document.getElementById=id=>id==='app'?app:null;document.createElement=tag=>new Element(tag);
 const window=new Target(),timers=new Map();let nextTimer=1,reloads=0;
 window.location={href:'https://delodrug.ru/?private-query=NEVER-READ#access=NEVER-READ',reload(){reloads++;}};
 window.setTimeout=(callback,delay)=>{const id=nextTimer++;timers.set(id,{callback,delay});return id;};
 window.clearTimeout=id=>timers.delete(id);
 // Execute the actual loader as an ordinary classic script, with no imports/build.
 new vm.Script(source,{filename:'startup.js'}).runInNewContext({window,document});
 return {app,spinner,document,window,timers,get bundle(){return document.head.children[0];},get reloads(){return reloads;},
  timeout(){assert.equal(timers.size,1);const [{callback,delay}]=timers.values();assert.equal(delay,20000);callback();},
  renderForm(){while(app.firstChild)app.removeChild(app.firstChild);const form=new Element('form');form.textContent='Форма с введёнными данными';app.appendChild(form);return form;}};
}

function assertStopped(h){
 assert.equal(h.timers.size,0);
 assert.equal(h.window.count('error'),0);
 assert.equal(h.window.count('unhandledrejection'),0);
}

function assertFallback(h,code){
 assert.equal(h.app.getAttribute('data-startup-error'),code);
 assert.equal(h.app.firstChild.getAttribute('role'),'alert');
 assert.match(h.app.textContent,/Не удалось загрузить приложение/);
 assert.match(h.app.textContent,/Проверьте подключение к интернету/);
 assertStopped(h);
}

test('loads only the server-selected native ESM entry; load completion still waits for explicit readiness',()=>{
 const h=harness();
 assert.equal(h.bundle.src,'/assets/js/app.js?v=20261125');
 assert.equal(h.bundle.type,'module');assert.equal(h.bundle.async,true);
 assert.equal(h.timers.size,1);assert.equal(h.window.count('error'),1);
 h.bundle.onload();
 assert.equal(h.timers.size,1,'bundle onload is not completion of async app bootstrap');
 assert.equal(h.app.firstChild,h.spinner);
});

for(const target of ['document','window'])test(`ready on ${target} removes watchdog/listeners and protects an existing form`,()=>{
 const h=harness(),lateError=h.bundle.onerror,form=h.renderForm();
 h[target].fire('pokemon:ready');
 assertStopped(h);assert.equal(h.document.count('pokemon:ready'),0);assert.equal(h.window.count('pokemon:ready'),0);
 assert.equal(h.bundle.onerror,null);assert.equal(h.bundle.onload,null);
 lateError({message:'late network error'});h.window.fire('error',{message:'late runtime error'});h.window.fire('unhandledrejection',{reason:'late rejection'});
 assert.equal(h.app.firstChild,form);assert.equal(h.app.getAttribute('data-startup-error'),null);
});

test('bundle network failure shows fixed text and an event-bound reload button without disclosing errors',()=>{
 const h=harness(),loadError=h.bundle.onerror;
 loadError({message:'PASSWORD-SENTINEL',filename:'https://private.invalid/TOKEN-SENTINEL'});
 assertFallback(h,'script-load');
 assert.doesNotMatch(h.app.textContent,/PASSWORD|TOKEN|private\.invalid|NEVER-READ/);
 const button=h.app.firstChild.children.find(child=>child.tagName==='BUTTON');
 assert.equal(button.type,'button');assert.equal(button.getAttribute('onclick'),null);
 button.fire('click');assert.equal(h.reloads,1);
 const fallback=h.app.firstChild;loadError();assert.equal(h.app.firstChild,fallback,'one failure must not recreate the error UI');
});

test('parse/runtime errors before readiness are visible without reading the error payload',()=>{
 const h=harness();
 h.window.fire('error',{message:'SyntaxError SECRET',filename:'/secret.js',error:new Error('SECRET')});
 assertFallback(h,'script-runtime');assert.doesNotMatch(h.app.textContent,/SECRET|secret\.js|SyntaxError/);
});

test('unhandled startup promise rejection has the same safe fallback',()=>{
 const h=harness();h.window.fire('unhandledrejection',{reason:{password:'SECRET',message:'private'}});
 assertFallback(h,'promise-rejection');assert.doesNotMatch(h.app.textContent,/SECRET|private/);
});

test('watchdog handles a stalled bundle; late successful bootstrap can replace fallback and become ready',()=>{
 const h=harness(),load=h.bundle.onload;
 h.timeout();assertFallback(h,'timeout');
 assert.equal(h.document.head.children.length,1,'do not cancel a potentially successful late download');
 load();const form=h.renderForm();h.document.fire('pokemon:ready');
 assert.equal(h.app.firstChild,form);assert.equal(h.app.getAttribute('data-startup-error'),null);
 assert.equal(h.document.count('pokemon:ready'),0);assert.equal(h.window.count('pokemon:ready'),0);assertStopped(h);
});

test('watchdog does not replace a form that has already rendered even when ready was not dispatched',()=>{
 const h=harness(),form=h.renderForm();h.timeout();
 assert.equal(h.app.firstChild,form);assert.equal(h.app.getAttribute('data-startup-error'),null);
 assertStopped(h);assert.equal(h.document.count('pokemon:ready'),0);
});

for(const asset of [null,'https://evil.invalid/app.bundle.js','//evil.invalid/assets/js/app.js','/assets/js/foreign.js','/assets/js/app.js#access=SECRET','/assets/js/app.js?token=SECRET','/assets/js/app.js?v=x&next=SECRET'])test(`rejects an unexpected bundle source: ${String(asset)}`,()=>{
 const h=harness(asset);assert.equal(h.bundle,undefined);assertFallback(h,'configuration');
 assert.doesNotMatch(h.app.textContent,/evil\.invalid|SECRET/);
});

test('accepts a content-addressed native module graph and retains its same-origin URL',()=>{
 const h=harness('/assets/js/build/0123456789abcdef/app.js?v=stable');
 assert.equal(h.bundle.type,'module');
 assert.equal(h.bundle.src,'/assets/js/build/0123456789abcdef/app.js?v=stable');
 h.document.fire('pokemon:ready');assertStopped(h);
});
for(const asset of ['/assets/js/build/not-a-hash/app.js','/assets/js/build/0123456789abcdef/../app.js','/assets/js/build/0123456789abcdef/app.js?next=SECRET'])test(`rejects an unexpected ESM graph path: ${asset}`,()=>{
 const h=harness(asset);assert.equal(h.bundle,undefined);assertFallback(h,'configuration');
});
