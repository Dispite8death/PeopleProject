import {FormGuard} from './form-guard.js';

export const esc=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const paths={grid:'M3 3h7v7H3z M14 3h7v7h-7z M3 14h7v7H3z M14 14h7v7h-7z',calendar:'M5 5h14a2 2 0 0 1 2 2v13H3V7a2 2 0 0 1 2-2z M7 2v6 M17 2v6 M3 11h18',users:'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2 M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8 M17 4a4 4 0 0 1 0 8 M22 21v-2a4 4 0 0 0-3-3.9',check:'m5 12 4 4L19 6',plus:'M12 5v14 M5 12h14',arrow:'M5 12h14 m-5-5 5 5-5 5',search:'M21 21l-5-5 M10 18a8 8 0 1 0 0-16 8 8 0 0 0 0 16',bell:'M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9 M10 21h4',chevron:'m9 5 7 7-7 7',clock:'M12 8v5l3 2 M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20',pin:'M20 10c0 6-8 12-8 12S4 16 4 10a8 8 0 0 1 16 0z M12 7a3 3 0 1 0 0 6 3 3 0 0 0 0-6',file:'M14 2H5v20h14V7z M14 2v6h6 M8 12h8 M8 16h6',logout:'M10 4H4v16h6 M10 12h12 m-4-4 4 4-4 4',info:'M12 11v6 M12 7h.01 M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20',close:'m6 6 12 12 M6 18 18 6',menu:'M4 6h16 M4 12h16 M4 18h16',settings:'M4 7h16 M4 17h16 M8 4v6 M16 14v6',mail:'M3 5h18v14H3z m0 0 9 8 9-8',spark:'m12 3 2.5 6.5L21 12l-6.5 2.5L12 21l-2.5-6.5L3 12l6.5-2.5z',book:'M12 5C7 2 2 4 2 4v16s5-2 10 1c5-3 10-1 10-1V4s-5-2-10 1z M12 5v16'};
export const icon=(name,cls='')=>`<svg class="icon ${cls}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="${paths[name]||paths.file}"/></svg>`;
export const initials=name=>name.split(' ').map(s=>s[0]).slice(0,2).join('');
export function date(value,options={}){return new Intl.DateTimeFormat('ru-RU',{timeZone:'Asia/Magadan',day:'numeric',month:'short',...options}).format(new Date(value));}
export const time=value=>date(value,{day:undefined,month:undefined,hour:'2-digit',minute:'2-digit'});
export const localDateTime=value=>{const parts=new Intl.DateTimeFormat('sv-SE',{timeZone:'Asia/Magadan',year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',hour12:false}).format(new Date(value));return parts.replace(' ','T');};
export const groupName=(groups,id)=>groups.find(g=>g.id===id)?.name||'Группа удалена';
export function emptyState(title,text,action=''){return `<div class="empty-state">${icon('file')}<h3>${esc(title)}</h3><p>${esc(text)}</p>${action}</div>`;}
export const badge=(code,label)=>`<span class="badge ${esc(code)}"><span></span>${esc(label)}</span>`;
export function toast(message){const el=document.querySelector('#toast');el.textContent=message;el.hidden=false;clearTimeout(toast.timer);toast.timer=setTimeout(()=>el.hidden=true,4500);}
const modalGuard=new FormGuard();
let modal=null,pendingDiscard=null,restoreFocus=null,restoreScroll=0;

function clearModalState(){
 modalGuard.clear();pendingDiscard=null;restoreFocus=null;restoreScroll=0;
}

function modalElement(){
 const el=document.querySelector('#modal');
 if(modal===el)return el;
 modal=el;
 // Повторный native cancel у CloseWatcher может быть non-cancelable.
 // Обрабатываем Escape до запроса закрытия, сохраняя тот же путь подтверждения.
 el.addEventListener('keydown',event=>{
  if(event.key!=='Escape'||event.isComposing)return;
  event.preventDefault();event.stopPropagation();
  if(pendingDiscard)continueEditing();else requestCloseModal();
 },{capture:true});
 el.addEventListener('cancel',event=>{
  event.preventDefault();
  if(pendingDiscard)continueEditing();else requestCloseModal();
 });
 el.addEventListener('close',()=>{
  // A programmatic close can be followed immediately by a new open before the
  // native close event is delivered. Do not reset that new form's snapshot.
  if(!el.open){clearModalState();el.replaceChildren();}
 });
 el.addEventListener('click',event=>{
  const control=event.target.closest('[data-form-guard-action]');
  if(!control)return;
  event.preventDefault();event.stopPropagation();
  if(control.dataset.formGuardAction==='continue')continueEditing();
  else if(control.dataset.formGuardAction==='discard'){
   const proceed=pendingDiscard;
   pendingDiscard=null;
   if(proceed)proceed();
  }
 });
 return el;
}

function continueEditing(){
 const el=modalElement(),content=el.querySelector('.modal-content');
 el.querySelector('.form-guard-prompt')?.remove();
 if(content){content.hidden=false;content.inert=false;}
 el.setAttribute('aria-labelledby','dialog-title');
 pendingDiscard=null;el.scrollTop=restoreScroll;
 if(restoreFocus?.isConnected&&!restoreFocus.disabled)restoreFocus.focus({preventScroll:true});
 restoreFocus=null;
}

function confirmDiscard(proceed){
 const el=modalElement();
 if(pendingDiscard)return false;
 pendingDiscard=proceed;restoreFocus=document.activeElement;restoreScroll=el.scrollTop;
 const content=el.querySelector('.modal-content');
 if(content){content.inert=true;content.hidden=true;}
 const prompt=document.createElement('section');
 prompt.className='form-guard-prompt';
 prompt.innerHTML=`<h2 id="form-guard-title">Закрыть без сохранения?</h2><p id="form-guard-description">В форме есть несохранённые изменения. Если закрыть её, введённые данные будут потеряны.</p><div class="form-guard-actions"><button class="button primary" type="button" data-form-guard-action="continue">Продолжить заполнение</button><button class="button secondary danger-quiet" type="button" data-form-guard-action="discard">Закрыть без сохранения</button></div>`;
 el.append(prompt);el.setAttribute('aria-labelledby','form-guard-title');
 prompt.setAttribute('role','alertdialog');prompt.setAttribute('aria-labelledby','form-guard-title');prompt.setAttribute('aria-describedby','form-guard-description');
 el.scrollTop=0;prompt.querySelector('[data-form-guard-action="continue"]').focus();
 return false;
}

function replaceModal(html){
 const el=modalElement();
 clearModalState();
 el.innerHTML=`<div class="modal-content"><button class="icon-button modal-close" type="button" data-action="close-modal" aria-label="Закрыть">${icon('close')}</button>${html}</div>`;
 el.setAttribute('aria-labelledby','dialog-title');
 const form=el.querySelector('form');
 if(form)modalGuard.track(form.id,()=>new FormData(form).entries());
 if(!el.open)el.showModal();
 else el.querySelector('input:not([disabled]),textarea:not([disabled]),select:not([disabled]),button')?.focus();
 return true;
}

// A dirty modal is kept intact while replacement waits for explicit discard.
export function openModal(html){
 const el=modalElement();
 if(el.open&&modalGuard.dirty)return confirmDiscard(()=>replaceModal(html));
 return replaceModal(html);
}

export function requestCloseModal(){
 const el=modalElement();
 if(!el.open)return true;
 if(modalGuard.dirty)return confirmDiscard(()=>closeModal());
 return closeModal();
}

// Successful actions and authorization changes close immediately. User-driven
// cancel buttons should call requestCloseModal(), or closeModal(false).
export function closeModal(force=true){
 if(!force)return requestCloseModal();
 const el=modalElement();
 clearModalState();el.close();el.replaceChildren();
 return true;
}

if(typeof window!=='undefined')window.addEventListener('beforeunload',event=>{
 if(modal?.open&&modalGuard.dirty){event.preventDefault();event.returnValue='';}
});
