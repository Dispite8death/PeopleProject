import {ApiError} from './domain.js';
export class HttpProvider {
  constructor(base){this.base=base.replace(/\/$/,'');this.pendingKeys=new Map();this.csrfToken=null;this.sessionPromise=null;}
  async ensureSession(){
    if(this.csrfToken)return;
    // Одновременные изменения используют один запрос сессии.
    if(!this.sessionPromise){
      this.sessionPromise=this.call('/auth/session').then(session=>{
        if(typeof session?.csrfToken!=='string'||!session.csrfToken)throw new ApiError('INVALID_RESPONSE','Сервер не выдал токен защиты формы. Обновите страницу.');
        this.csrfToken=session.csrfToken;
      }).finally(()=>{this.sessionPromise=null;});
    }
    await this.sessionPromise;
  }
  async login(email,password){
    const result=await this.call('/auth/login','POST',{email,password},{idempotent:false});
    this.csrfToken=result.csrfToken;
    return result;
  }
  async logout(){
    const result=await this.call('/auth/logout','POST',{}, {idempotent:false});
    this.csrfToken=result.csrfToken;
  }
  async call(path,method='GET',body,{idempotent=true}={}){
    if(body)await this.ensureSession();
    let response;
    const serialized=body?JSON.stringify(body):undefined,signature=body&&idempotent?`${method} ${path} ${serialized}`:null;
    if(signature&&!this.pendingKeys.has(signature))this.pendingKeys.set(signature,crypto.randomUUID());
    try {response=await fetch(this.base+path,{method,credentials:'same-origin',headers:{Accept:'application/json',...(body?{'Content-Type':'application/json','X-CSRF-Token':this.csrfToken,...(signature?{'Idempotency-Key':this.pendingKeys.get(signature)}:{})}:{} )},body:serialized,signal:AbortSignal.timeout(15000)});}
    catch {throw new ApiError('NETWORK_ERROR','Сервер недоступен. Изменения не подтверждены. Повторите попытку.');}
    let payload;try{payload=await response.json();}catch{throw new ApiError('INVALID_RESPONSE','Сервер вернул некорректный ответ.');}
    if(signature&&(response.ok||response.status<500))this.pendingKeys.delete(signature);
    if(payload?.error?.code==='CSRF_FAILED')this.csrfToken=null;
    if(!response.ok) throw new ApiError(payload?.error?.code||'HTTP_ERROR',payload?.error?.message||'Не удалось выполнить запрос.',payload?.error?.fields||{});
    if(!payload||typeof payload!=='object'||!Object.hasOwn(payload,'data'))throw new ApiError('INVALID_RESPONSE','Сервер вернул ответ без данных.');
    return payload.data;
  }
  submitFeedback(data){return this.call('/feedback','POST',data);}
  getFeedback(){return this.call('/feedback');}
  issueAccess(id){return this.call(`/admin/users/${encodeURIComponent(id)}/access`,'POST',{}, {idempotent:false});}
  async completeAccess(token,password){
    const result=await this.call('/auth/access','POST',{token,password},{idempotent:false});
    if(typeof result?.csrfToken!=='string'||!result.csrfToken)throw new ApiError('INVALID_RESPONSE','Сохранение пароля не подтверждено. Попробуйте войти с новым паролем.');
    this.csrfToken=result.csrfToken;
    return result;
  }
  getNotificationDelivery(){return this.call('/profile/notifications');}
  setNotificationChannel(channel){return this.call('/profile/notifications','POST',{channel});}
  getMaxStatus(){return this.call('/profile/max');}
  createMaxCode(consent){return this.call('/profile/max/code','POST',{consent},{idempotent:false});}
  setMaxNotifications(enabled){return this.call('/profile/max/preferences','POST',{enabled});}
  unlinkMax(){return this.call('/profile/max/unlink','POST',{});}
  getWorkspace(){return this.call('/workspace');}
  getScheduleOverview(){return this.call('/admin/schedules');}
  getScheduleSettings(){return this.call('/admin/schedules/settings');}
  saveScheduleSettings(data){return this.call('/admin/schedules/settings','PATCH',data);}
  getGroupSchedule(id){return this.call(`/admin/schedules/groups/${encodeURIComponent(id)}`);}
  saveGroupSchedule(id,data){return this.call(`/admin/schedules/groups/${encodeURIComponent(id)}`,'PATCH',data);}
  previewScheduleImport(data){return this.call('/admin/schedules/import/preview','POST',data,{idempotent:false});}
  applyScheduleImport(data){return this.call('/admin/schedules/import/apply','POST',data);}
  exportSchedules(){return this.call('/admin/schedules/export');}
  getNotificationQuota(){return this.call('/admin/notifications/quota');}
  getEmailQueue(filters={}){const query=new URLSearchParams();for(const key of ['state','search','page','perPage'])if(filters[key]!==undefined&&filters[key]!==null&&filters[key]!=='')query.set(key,String(filters[key]));return this.call(`/admin/notifications/email-queue${query.toString()?'?'+query.toString():''}`);}
  getEmailQueueItem(id){return this.call(`/admin/notifications/email-queue/${encodeURIComponent(id)}`);}
  updateEmailQueueItem(id,data){return this.call(`/admin/notifications/email-queue/${encodeURIComponent(id)}`,'PATCH',data);}
  getRequestAvailability(data){return this.call('/requests/availability','POST',data,{idempotent:false});}
  getAnalytics(filters={}){
    const params=new URLSearchParams();
    for(const key of ['lifecycle','type','from','to','page','perPage']){
      const value=filters[key];
      if(value!==undefined&&value!==null&&value!=='')params.set(key,String(value));
    }
    const query=params.toString();
    return this.call(`/admin/analytics${query?'?'+query:''}`);
  }
  getParticipationProfiles(filters={}){const params=new URLSearchParams();for(const key of ['kind','search','page','perPage'])if(filters[key]!==undefined&&filters[key]!==null&&filters[key]!=='')params.set(key,String(filters[key]));return this.call(`/admin/analytics/profiles${params.toString()?'?'+params.toString():''}`);}
  getParticipationProfile(kind,id,filters={}){if(!['students','groups'].includes(kind))throw new ApiError('VALIDATION_ERROR','Неизвестный тип профиля.');const params=new URLSearchParams();for(const key of ['page','perPage'])if(filters[key]!==undefined&&filters[key]!==null&&filters[key]!=='')params.set(key,String(filters[key]));return this.call(`/admin/analytics/profiles/${kind}/${encodeURIComponent(id)}${params.toString()?'?'+params.toString():''}`);}
  getAnalyticsRequest(id){return this.call(`/admin/analytics/requests/${encodeURIComponent(id)}`);}
  getRequest(id){return this.call(`/requests/${encodeURIComponent(id)}`);}
  createRequest(data){const {demoSchedule,...payload}=data;return this.call('/requests','POST',payload);}
  updateRequest(id,data){return this.call(`/requests/${encodeURIComponent(id)}`,'PATCH',data);}
  changeLifecycle(id,action){return this.call(`/requests/${encodeURIComponent(id)}/${action}`,'POST',{});}
  decideGroup(id,decision){return this.call(`/group-approvals/${encodeURIComponent(id)}/decision`,'POST',{decision});}
  respondInvitation(id,action){return this.call(`/invitations/${encodeURIComponent(id)}/response`,'POST',{action});}
  saveUser(data){const {id,...payload}=data;return this.call(`/admin/users${id?'/'+encodeURIComponent(id):''}`,id?'PATCH':'POST',payload);}
  saveGroup(data){const {id,status,...payload}=data;return this.call(`/admin/groups${id?'/'+encodeURIComponent(id):''}`,id?'PATCH':'POST',payload);}
}
