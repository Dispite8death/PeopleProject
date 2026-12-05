import {esc,icon} from './ui.js';

export function renderRequestGroupPicker(groups,selectedIds=[]){
 const ordered=[...groups].sort((a,b)=>Number(a.status==='draft')-Number(b.status==='draft')||a.name.localeCompare(b.name,'ru',{numeric:true}));
 const drafts=ordered.filter(group=>group.status==='draft').length;
 const available=ordered.length-drafts;
 return `<div id="group-picker">
  <p class="field-note group-picker-summary">Доступно для приглашения: <strong>${available}</strong>${drafts?`. Черновиков: <strong>${drafts}</strong>`:''}.</p>
  ${drafts?'<p class="field-note group-picker-explanation">Группы из расписания создаются как черновики. Они станут доступны для приглашения после назначения старосты и активации группы.</p>':''}
  <label class="search-field">${icon('search')}<input id="group-search" placeholder="Найти группу" aria-label="Найти группу"></label>
  <div class="group-options">${ordered.map(group=>{
   const draft=group.status==='draft';
   return `<label class="check-option${draft?' request-group-draft':''}" data-group-name="${esc(`${group.name} ${group.faculty||''}`.toLocaleLowerCase('ru'))}">
    <input type="checkbox" name="groupIds" value="${esc(group.id)}" ${selectedIds.includes(group.id)?'checked':''} ${draft?'disabled':''}>
    <span>${esc(group.name)}<small>${esc(group.faculty||'')}</small>${draft?'<small class="request-group-reason">Черновик: сначала назначьте старосту</small>':''}</span>
   </label>`;
  }).join('')}</div>
  <p class="field-note group-picker-empty" role="status" aria-live="polite" ${ordered.length?'hidden':''}>Группы пока не добавлены. Обратитесь к администратору.</p>
 </div>`;
}

export function filterRequestGroups(container,query){
 if(!container)return 0;
 const normalized=String(query??'').trim().toLocaleLowerCase('ru');
 const rows=[...container.querySelectorAll('[data-group-name]')];
 let visible=0;
 for(const row of rows){
  row.hidden=!row.dataset.groupName.includes(normalized);
  if(!row.hidden)visible++;
 }
 const empty=container.querySelector('.group-picker-empty');
 if(empty){
  empty.hidden=visible>0;
  empty.textContent=rows.length?'По этому запросу групп нет. Измените название или очистите поиск.':'Группы пока не добавлены. Обратитесь к администратору.';
 }
 return visible;
}
