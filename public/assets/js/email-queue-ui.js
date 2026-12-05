import {esc,icon,openModal,closeModal,toast,localDateTime} from './ui.js';

export const EMAIL_STATES={pending:'Ожидает отправки',sending:'Отправляется',sent:'Отправлено',failed:'Ошибка отправки',cancelled:'Отменено',uncertain:'Доставка не подтверждена'};
const action=(name,label,extra='',primary=false)=>`<button type="button" class="button ${primary?'primary':'secondary'}" data-email-queue-action="${name}" ${extra}>${label}</button>`;
const when=value=>{if(!value)return '—';const date=new Date(value);return Number.isNaN(date.getTime())?'Неизвестно':new Intl.DateTimeFormat('ru-RU',{timeZone:'Asia/Magadan',day:'numeric',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit'}).format(date);};
const stateLabel=state=>EMAIL_STATES[state]||'Неизвестное состояние';
const DELIVERY_REASONS={
 ADMIN_CANCELLED:'Отменено администратором',MANUAL_RETRY_REQUESTED:'Назначена одна ручная попытка отправки',
 POLICY_SUPPRESSED:'Не отправляется по новым правилам уведомлений',CAPACITY_REOPENED:'Набор снова открыт; сообщение о заполнении больше не актуально',
 NOTIFICATION_OBSOLETE:'Уведомление устарело',STALE:'Уведомление устарело',REQUEST_CLOSED:'Заявка уже закрыта',
 EMAIL_CHANGED:'Получатель изменил адрес почты',CHANNEL_CHANGED:'Получатель выбрал другой канал уведомлений',USER_INACTIVE:'Учётная запись получателя неактивна',
 SMTP_AUTH_FAILED:'Почтовый сервис не принял данные входа',SMTP_CONNECTION_FAILED:'Не удалось соединиться с почтовым сервисом',SMTP_CONNECT_FAILED:'Не удалось соединиться с почтовым сервисом',
 SMTP_TEMPORARY_FAILURE:'Почтовый сервис временно недоступен',SMTP_RECIPIENT_REJECTED:'Почтовый сервис отклонил адрес получателя',SMTP_SENDER_REJECTED:'Почтовый сервис отклонил адрес отправителя',SMTP_REJECTED:'Почтовый сервис отклонил письмо',
 SMTP_DELIVERY_UNCERTAIN:'Исход отправки неизвестен',WORKER_INTERRUPTED:'Обработка прервалась; исход отправки неизвестен',UNEXPECTED_DELIVERY_ERROR:'Исход отправки неизвестен',SMTP_DELIVERY_ERROR:'Не удалось подтвердить доставку',
 TEMPLATE_ERROR:'Не удалось подготовить содержимое письма',MAIL_INVALID_MESSAGE:'Не удалось подготовить содержимое письма',MAIL_INVALID_RECIPIENT:'Некорректный адрес получателя',MAIL_TEST_RECIPIENT_BLOCKED:'Адрес не входит в разрешённый список тестовой отправки',
 MAIL_CONFIG_INVALID:'Нужно проверить настройки почты',MAIL_NOT_CONFIGURED:'Отправка почты ещё не настроена',MAIL_DEPENDENCY_MISSING:'На сервере недоступен компонент отправки почты',MAIL_EXTENSION_MISSING:'На сервере недоступен компонент отправки почты',
};
export const emailDeliveryReason=code=>Object.hasOwn(DELIVERY_REASONS,code)?DELIVERY_REASONS[code]:'Причину нужно уточнить';
export function emailItemActions(item){
 const permitted={pending:['reschedule','cancel'],failed:['cancel','retry']};
 return (item.allowedActions||[]).filter(name=>(permitted[item.state]||[]).includes(name));
}
export function emailDelay(value,now){
 if(!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(value||''))throw new Error('Укажите дату и время отправки по Магадану.');
 const date=new Date(value+':00+11:00');
 if(Number.isNaN(date.getTime())||localDateTime(date)!==value)throw new Error('Укажите действительную дату и время.');
 const current=Date.parse(now);if(!Number.isFinite(current))throw new Error('Обновите очередь, чтобы получить актуальное время сервера.');
 if(date.getTime()<=current)throw new Error('Время отправки должно быть в будущем.');
 if(date.getTime()>current+30*86400000)throw new Error('Отложить письмо можно не более чем на 30 дней.');
 return date.toISOString();
}
export function renderQueueItem(item,{expanded=false,loading=false,details=null}={}){
 const person=item.recipient||{},notice=item.notification||{},allowed=emailItemActions(item),entry=details||item;
 return `<article class="email-queue-card ${esc(item.state)}"><div class="email-queue-card-heading"><span class="email-queue-state ${esc(item.state)}">${esc(stateLabel(item.state))}</span><span class="email-queue-attempts">Попыток: ${esc(item.attempts??0)}</span></div><h3>${esc(notice.title||'Уведомление')}</h3><p class="email-queue-recipient"><strong>${esc(person.name||'Пользователь')}</strong><span>${esc(person.email||'Адрес не указан')}</span></p><div class="email-queue-timing"><span>Создано <strong>${esc(when(item.createdAt))}</strong></span><span>${item.state==='sent'?'Отправлено':'Не раньше'} <strong>${esc(when(item.state==='sent'?item.sentAt:item.availableAt))}</strong></span></div>${item.lastError?`<p class="email-queue-last-error">Причина: ${esc(emailDeliveryReason(item.lastError))}</p>`:''}${item.blockedReason?`<p class="email-queue-blocked">${esc(item.blockedReason)}</p>`:''}${item.state==='uncertain'?'<p class="email-queue-blocked">Почтовый сервер мог уже принять письмо. Повторная отправка недоступна, чтобы получатель не получил дубликат.</p>':''}<div class="email-queue-card-actions">${action('details',expanded?'Скрыть письмо':'Посмотреть письмо',`data-id="${esc(item.id)}" aria-expanded="${expanded}" aria-controls="email-details-${esc(item.id)}"`)}<div>${allowed.includes('reschedule')?action('reschedule','Изменить время',`data-id="${esc(item.id)}"`):''}${allowed.includes('retry')?action('retry','Повторить один раз',`data-id="${esc(item.id)}"`):''}${allowed.includes('cancel')?action('cancel','Отменить письмо',`data-id="${esc(item.id)}"`):''}</div></div>${expanded?`<section class="email-queue-details" id="email-details-${esc(item.id)}" aria-label="Содержимое письма">${loading?'<p role="status">Загружаем письмо…</p>':`<dl><div><dt>Получатель в очереди</dt><dd>${esc(entry.recipient?.email)}</dd></div><div><dt>Текущая почта профиля</dt><dd>${esc(entry.recipient?.currentEmail||'Не указана')}</dd></div><div><dt>Канал уведомлений</dt><dd>${esc(({email:'Почта',max:'MAX',none:'Отключены'})[entry.recipient?.channel]||'Неизвестен')}</dd></div>${entry.lastError?`<div><dt>Диагностический код</dt><dd><code>${esc(entry.lastError)}</code></dd></div>`:''}</dl><h4>${esc(entry.notification?.title||'Уведомление')}</h4><div class="email-queue-body">${esc(entry.notification?.text||'Текст отсутствует')}</div><p class="field-note">Адрес и содержимое формируются событием платформы. В очереди они доступны для просмотра; произвольно изменить их нельзя.</p>`}</section>`:''}</article>`;
}
function queueErrors(error){const result=[error?.message||'Не удалось выполнить действие.'];for(const value of Object.values(error?.fields||{}))for(const part of Array.isArray(value)?value:[value]){const message=typeof part==='string'?part:part?.message;if(message)result.push(message);}return [...new Set(result)];}

export class EmailQueueManager{
 constructor({getApi,paint,isActive,onUnauthorized}){Object.assign(this,{getApi,paint,isActive,onUnauthorized});this.filters={state:'all',search:'',page:1,perPage:25};this.data=null;this.quota=null;this.errors=[];this.loading=false;this.saving=false;this.expanded=null;this.details=new Map();this.detailLoading=null;this.editing=null;this.sequence=0;}
 repaint(){if(this.isActive())this.paint();}
 async load(filters=this.filters){
  if(this.saving)return;const sequence=++this.sequence;this.filters={...filters,perPage:25};this.loading=true;this.errors=[];this.repaint();
  try{const [data,quota]=await Promise.all([this.getApi().getEmailQueue(this.filters),this.getApi().getNotificationQuota().catch(()=>null)]);if(sequence!==this.sequence)return;
   this.data=data;this.quota=quota;this.details.clear();this.expanded=null;
   if(data.pagination.page>Math.max(1,data.pagination.pages)){this.loading=false;await this.load({...this.filters,page:Math.max(1,data.pagination.pages)});return;}
  }catch(error){if(error.code==='UNAUTHORIZED')this.onUnauthorized?.(error);else this.errors=queueErrors(error);}finally{if(sequence===this.sequence){this.loading=false;this.repaint();}}
 }
 render(){
  const counts=this.data?.counts||{},pagination=this.data?.pagination;
  return `<div class="email-queue-manager" aria-busy="${this.loading||this.saving}"><div class="page-heading"><div><div class="eyebrow">УВЕДОМЛЕНИЯ</div><h1>Очередь почты</h1><p>Проверяйте доставку и управляйте ещё не отправленными письмами. Все даты и время — по Магадану.</p></div><div class="heading-actions">${action('refresh','Обновить очередь',this.loading||this.saving?'disabled':'')}</div></div>${this.renderQuota()}<div class="email-queue-info">${icon('info')}<p>Можно отложить ожидающее письмо, отменить ожидающее или ошибочное, а после безопасной ошибки — повторить одну попытку. Общий лимит отправок действует и при ручных действиях.</p></div><section class="email-queue-overview" aria-label="Состояние очереди">${[['pending','Ждут отправки'],['sent','Отправлено'],['failed','Ошибки'],['uncertain','Не подтверждены']].map(([state,label])=>`<button type="button" class="email-queue-counter ${state}" data-email-queue-action="filter" data-state="${state}" aria-pressed="${this.filters.state===state}"><strong>${esc(counts[state]??0)}</strong><span>${label}</span></button>`).join('')}</section><form class="panel email-queue-filters" data-email-queue-form="filters"><label>Состояние<select name="state"><option value="all">Все состояния</option>${Object.entries(EMAIL_STATES).map(([value,label])=>`<option value="${value}"${this.filters.state===value?' selected':''}>${label}</option>`).join('')}</select></label><label>Найти письмо<input type="search" name="search" value="${esc(this.filters.search)}" maxlength="254" placeholder="Имя, адрес или тема"></label><button type="submit" class="button primary" ${this.loading||this.saving?'disabled':''}>Найти</button>${action('reset','Сбросить')}</form>${this.errors.length?`<div class="email-queue-error" role="alert" tabindex="-1" id="email-queue-error"><strong>Не удалось обновить очередь</strong><ul>${this.errors.map(message=>`<li>${esc(message)}</li>`).join('')}</ul></div>`:''}${this.loading?'<section class="panel email-queue-empty" role="status">Загружаем очередь…</section>':!this.data?`<section class="panel email-queue-empty"><p>Очередь пока не загружена.</p>${action('refresh','Повторить загрузку')}</section>`:this.data.items.length?`<section class="email-queue-list" aria-label="Почтовые уведомления">${this.data.items.map(item=>renderQueueItem(item,{expanded:this.expanded===item.id,loading:this.detailLoading===item.id,details:this.details.get(item.id)})).join('')}</section>`:'<section class="panel email-queue-empty"><h2>Писем не найдено</h2><p>Измените фильтр или подождите новых событий платформы.</p></section>'}${pagination?`<div class="email-queue-pagination">${action('page','← Назад',`data-page-number="${pagination.page-1}" ${pagination.page<=1||this.loading?'disabled':''}`)}<span>Страница ${esc(pagination.page)} из ${esc(Math.max(1,pagination.pages))}<small>Найдено писем: ${esc(pagination.total)}</small></span>${action('page','Вперёд →',`data-page-number="${pagination.page+1}" ${pagination.page>=pagination.pages||this.loading?'disabled':''}`)}</div>`:''}</div>`;
 }
 renderQuota(){const quota=this.quota;if(!quota)return '';return `<section class="email-queue-quota" aria-label="Ограничение отправок"><div><span>За последние ${esc(quota.windowHours??24)} часа</span><strong>${esc(quota.used)} <small>из ${esc(quota.limit)} писем</small></strong></div><div><span>Доступно отправок</span><strong>${esc(quota.remaining)}</strong></div><p>Отложено из-за лимита: <strong>${esc(quota.deferred??0)}</strong>. Лишние письма сохраняются в очереди.${quota.nextAvailableAt?` Ближайшее освобождение лимита: ${esc(when(quota.nextAvailableAt))}.`:''}</p></section>`;}
 async toggleDetails(id){
  if(this.expanded===id){this.expanded=null;this.repaint();return;}
  this.expanded=id;this.errors=[];
  if(this.details.has(id)){this.repaint();return;}
  this.detailLoading=id;this.repaint();
  try{const item=await this.getApi().getEmailQueueItem(id);this.details.set(id,item);const index=this.data.items.findIndex(row=>row.id===id);if(index>=0)this.data.items[index]=item;}
  catch(error){if(error.code==='UNAUTHORIZED')this.onUnauthorized?.(error);else this.errors=queueErrors(error);if(this.expanded===id)this.expanded=null;}
  finally{if(this.detailLoading===id)this.detailLoading=null;this.repaint();}
 }
 openAction(item,name){
  if(!emailItemActions(item).includes(name))return;
  this.editing={item,name};const recipient=item.recipient||{},notice=item.notification||{};
  const title=name==='reschedule'?'Когда отправить письмо?':name==='cancel'?'Отменить это письмо?':'Повторить отправку один раз?';
  const explanation=name==='reschedule'?'Укажите самое раннее время отправки. Квота, выбранный канал уведомлений и актуальность события по-прежнему проверяются.':name==='cancel'?'Письмо будет убрано из отправки. Уведомление в личном кабинете пользователя сохранится.': 'Доступна одна ручная попытка после ошибки, при которой сервер не принял письмо. Лимит не сбрасывается; автоматических повторов этой попытки не будет.';
  const serverTime=Date.parse(this.data.serverTime),defaultDate=new Date(Math.max(Number.isFinite(serverTime)?serverTime+5*60000:Date.now()+5*60000,Date.parse(item.availableAt)||0));
  const form=name==='reschedule'?`<form data-email-queue-form="reschedule"><div class="form-error" role="alert" tabindex="-1" hidden></div><label>Не раньше · Магадан<input name="deliverAfter" type="datetime-local" value="${esc(localDateTime(defaultDate))}" required></label><p class="field-note">Можно отложить максимум на 30 дней. Это время постановки на отправку, доставка может занять дольше.</p><div class="form-footer"><button type="button" class="button secondary" data-action="close-modal">Отмена</button><button type="submit" class="button primary">Изменить время</button></div></form>`:`<div class="form-error" role="alert" tabindex="-1" hidden></div><div class="form-footer"><button type="button" class="button secondary" data-action="close-modal">Назад</button>${action('confirm',name==='cancel'?'Отменить письмо':'Повторить одну попытку','',true)}</div>`;
  openModal(`<h2 id="dialog-title">${title}</h2><p class="email-queue-modal-recipient">${esc(recipient.name)} · ${esc(recipient.email)}</p><p><strong>${esc(notice.title)}</strong></p><p class="modal-intro">${explanation}</p>${form}`);
 }
 async commit(deliverAfter){
  if(this.saving||!this.editing)return;const {item,name}=this.editing;if(!emailItemActions(item).includes(name))return;
  this.saving=true;this.repaint();const controls=[...document.querySelectorAll('#modal button')];for(const control of controls)control.disabled=true;
  try{
   const payload={action:name,expectedVersion:item.version};if(name==='reschedule')payload.deliverAfter=emailDelay(deliverAfter,this.data.serverTime);
   await this.getApi().updateEmailQueueItem(item.id,payload);this.editing=null;closeModal();this.saving=false;await this.load();toast(name==='cancel'?'Письмо отменено':name==='retry'?'Письмо возвращено в очередь на одну попытку':'Время отправки изменено');
  }catch(error){if(error.code==='UNAUTHORIZED'){closeModal();this.onUnauthorized?.(error);}else{const holder=document.querySelector('#modal .form-error');if(holder){holder.textContent=queueErrors(error).join(' ');holder.hidden=false;holder.focus();}else this.errors=queueErrors(error);}}
  finally{this.saving=false;for(const control of controls)if(control.isConnected)control.disabled=false;this.repaint();}
 }
 handleClick(event,control){
  const name=control.dataset.emailQueueAction;if(!name)return false;event.preventDefault();if(this.saving)return true;
  if(name==='refresh'){void this.load();return true;}
  if(name==='reset'){void this.load({state:'all',search:'',page:1,perPage:25});return true;}
  if(name==='filter'){void this.load({...this.filters,state:control.dataset.state,page:1});return true;}
  if(name==='page'){void this.load({...this.filters,page:Number(control.dataset.pageNumber)});return true;}
  if(name==='details'){void this.toggleDetails(control.dataset.id);return true;}
  if(['reschedule','cancel','retry'].includes(name)){const item=this.details.get(control.dataset.id)||this.data?.items.find(row=>row.id===control.dataset.id);if(item)this.openAction(item,name);return true;}
  if(name==='confirm'){void this.commit();return true;}return true;
 }
 handleSubmit(event){
  const form=event.target,name=form.dataset.emailQueueForm;if(!name)return false;event.preventDefault();const fields=new FormData(form);
  if(name==='filters')void this.load({state:fields.get('state'),search:fields.get('search').trim(),page:1,perPage:25});
  if(name==='reschedule')void this.commit(fields.get('deliverAfter'));
  return true;
 }
}
