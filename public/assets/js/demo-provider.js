import {makeSeed} from './seed.js';
import {ApiError,validateRequest,overlap} from './domain.js';

const clone=x=>structuredClone(x);
const KEY='pokemon.demo.v1';
// Browser simulation only. These checks provide no production concurrency or security guarantees.
export class DemoProvider {
  constructor({storage=globalThis.localStorage,delay=160,now=Date.now}={}) {
    this.storage=storage;this.delay=delay;this.now=now;this.actorId='t1';this.scenario='normal';
    const saved=storage?.getItem(KEY);
    try {this.state=saved?JSON.parse(saved):makeSeed(this.now());if(this.state.version!==1) throw Error();}
    catch {this.state=makeSeed(this.now());}
    this.normalizeState();
  }
  normalizeState(){
    for(const user of this.state.users)user.active??=true;
    for(const group of this.state.groups)group.status??=group.leaderId?'active':'draft';
    for(const invitation of this.state.invitations)invitation.reservedAt??=null;
    this.state.notifications??=[];
  }
  async pause(){if(this.delay) await new Promise(r=>setTimeout(r,this.delay));}
  save(){this.storage?.setItem(KEY,JSON.stringify(this.state));}
  actor(){return this.state.users.find(u=>u.id===this.actorId);}
  async setActor(id){if(!this.state.users.some(u=>u.id===id)) throw new ApiError('NOT_FOUND','Пользователь не найден.');this.actorId=id;}
  async getDemoActors(){return clone(this.state.users);}
  async reset(){this.state=makeSeed(this.now());this.normalizeState();this.actorId='t1';this.scenario='normal';this.save();}
  async setScenario(value){this.scenario=value;}
  responsible(group){return group.curatorId || group.leaderId;}
  request(id){const e=this.state.requests.find(e=>e.id===id);if(!e) throw new ApiError('NOT_FOUND','Заявка не найдена.');return e;}
  eventStarted(request){return this.now()>=Date.parse(request.startsAt);}
  eventEnded(request){return this.now()>=Date.parse(request.endsAt);}
  count(id){return this.state.invitations.filter(i=>i.requestId===id&&i.response==='accepted').length;}
  reservationQueue(id){return this.state.invitations.filter(i=>i.requestId===id&&i.response==='reserved').sort((a,b)=>(a.reservedAt||'').localeCompare(b.reservedAt||'')||a.id.localeCompare(b.id));}
  reservationTime(){return new Date(Math.max(this.now(),...this.state.invitations.map(i=>Date.parse(i.reservedAt)||0))+1).toISOString();}
  hasParticipationConflict(invitation){const request=this.request(invitation.requestId);return this.state.invitations.some(other=>other.userId===invitation.userId&&other.requestId!==request.id&&other.response==='accepted'&&this.request(other.requestId).lifecycle==='active'&&overlap(request,this.request(other.requestId)));}
  notifyParticipant(invitation,title,text){this.state.notifications.push({id:globalThis.crypto.randomUUID(),userId:invitation.userId,requestId:invitation.requestId,title,text,createdAt:new Date(this.now()).toISOString()});}
  declineConflictingInvitations(invitation){
    const request=this.request(invitation.requestId);
    for(const other of this.state.invitations){
      if(other.userId!==invitation.userId||other.requestId===request.id||!['pending','reserved'].includes(other.response)||this.request(other.requestId).lifecycle!=='active'||!overlap(request,this.request(other.requestId)))continue;
      if(other.response==='reserved')this.notifyParticipant(other,'Резерв больше недоступен',this.request(other.requestId).title+': проверьте свои мероприятия и приглашения.');
      other.response='declined';other.reservedAt=null;
    }
  }
  promoteReserved(request){
    if(request.lifecycle!=='active'||this.eventStarted(request))return;
    for(const invitation of this.reservationQueue(request.id)){
      if(request.limit!==null&&this.count(request.id)>=request.limit)break;
      const user=this.state.users.find(item=>item.id===invitation.userId);
      const approved=this.state.approvals.some(item=>item.requestId===request.id&&item.groupId===invitation.groupId&&item.decision==='approved');
      if(!user||user.active===false||!user.roles.includes('student')||!approved||this.hasParticipationConflict(invitation)){
        invitation.response='declined';invitation.reservedAt=null;
        this.notifyParticipant(invitation,'Резерв больше недоступен',request.title+': проверьте свои мероприятия и приглашения.');
        continue;
      }
      invitation.response='accepted';invitation.reservedAt=null;
      this.declineConflictingInvitations(invitation);
      this.notifyParticipant(invitation,'Место освободилось',request.title+': ваше участие автоматически подтверждено из резерва.');
    }
    if(request.limit===null||this.count(request.id)>=request.limit)request.needsRefill=false;
  }
  present(e){
    const approvals=this.state.approvals.filter(a=>a.requestId===e.id);
    const count=this.count(e.id);
    const full=e.limit!==null&&count>=e.limit;
    const recruitment=full?'full':e.needsRefill?'refill':approvals.some(a=>a.decision==='approved')?'open':'awaiting_approvals';
    const own=e.authorId===this.actorId;
    return {...clone(e),participantCount:count,reservedCount:this.reservationQueue(e.id).length,recruitment,status:e.lifecycle==='active'?recruitment:e.lifecycle,
      approvalsCount:approvals.filter(a=>a.decision==='approved').length,groupsCount:approvals.length,
      allowedActions:own&&e.lifecycle==='active'?['edit','cancel','complete']:[],
    };
  }
  presentInvite(i){
    const e=this.present(this.request(i.requestId));
    const approved=this.state.approvals.some(a=>a.requestId===e.id&&a.groupId===i.groupId&&a.decision==='approved');
    const state=e.lifecycle!=='active'?e.lifecycle:i.response==='pending'&&e.recruitment==='full'?'full':i.response;
    let allowedActions=[];
    if(i.userId===this.actorId&&this.actor().active!==false&&this.actor().roles.includes('student')&&e.lifecycle==='active'&&approved&&!this.eventEnded(e)) allowedActions=this.eventStarted(e)?(i.response==='pending'?['decline']:[]):['accepted','reserved'].includes(i.response)?['withdraw']:i.response==='pending'?(e.recruitment==='full'?['reserve','decline']:['accept','decline']):[];
    return {...clone(i),state,request:e,allowedActions,reservationPosition:i.response==='reserved'?this.reservationQueue(e.id).findIndex(item=>item.id===i.id)+1:null,reservedAt:i.response==='reserved'?i.reservedAt:null};
  }
  async getWorkspace(){
    await this.pause();
    if(this.scenario==='error'){this.scenario='normal';throw new ApiError('NETWORK_ERROR','Не удалось загрузить данные. Проверьте соединение и повторите попытку.');}
    const s=this.state,u=this.actor();
    const approvals=s.approvals.filter(a=>this.responsible(s.groups.find(g=>g.id===a.groupId))===u.id).map(a=>({...clone(a),request:this.present(this.request(a.requestId)),allowedActions:a.decision==='pending'&&this.request(a.requestId).lifecycle==='active'?['approve','reject']:[]}));
    return {viewer:clone(u),groups:clone(s.groups),users:u.roles.includes('admin')?clone(s.users):[],
      requests:this.scenario==='empty'?[]:s.requests.filter(e=>e.authorId===u.id).map(e=>this.present(e)),
      approvals:this.scenario==='empty'?[]:approvals,
      invitations:this.scenario==='empty'?[]:s.invitations.filter(i=>i.userId===u.id).map(i=>this.presentInvite(i)),
      schedule:{connected:false,demoAvailable:true},notifications:[...s.notifications.filter(item=>item.userId===u.id).slice(-50).reverse().map(({userId,...item})=>clone(item)),{title:'Добро пожаловать в ПОКЕМОН',text:'Здесь преподаватели и студенты собирают команды для университетских дел.'},{title:'Демонстрационное пространство',text:'Все люди и ответы вымышлены. Письма не отправляются.'}],mode:'demo'};
  }
  async getRequest(id){
    await this.pause();const e=this.request(id),u=this.actor(),s=this.state;
    const representative=s.approvals.some(a=>a.requestId===id&&this.responsible(s.groups.find(g=>g.id===a.groupId))===u.id);
    const invited=s.invitations.some(i=>i.requestId===id&&i.userId===u.id);
    if(e.authorId!==u.id&&!representative&&!invited) throw new ApiError('FORBIDDEN','Нет доступа к заявке.');
    const result={request:this.present(e),author:s.users.find(u=>u.id===e.authorId)?.name,approvals:[],responses:[]};
    if(e.authorId===u.id){
      result.approvals=s.approvals.filter(a=>a.requestId===id).map(a=>({...clone(a),responsibleName:s.users.find(u=>u.id===this.responsible(s.groups.find(g=>g.id===a.groupId)))?.name||null}));
      result.responses=s.invitations.filter(i=>i.requestId===id).map(i=>({id:i.id,userId:i.userId,name:s.users.find(u=>u.id===i.userId)?.name,groupId:i.groupId,response:i.response==='withdrawn'?'declined':i.response,reservationPosition:i.response==='reserved'?this.reservationQueue(id).findIndex(item=>item.id===i.id)+1:null}));
    }
    return result;
  }
  async createRequest(data){
    await this.pause();if(!this.actor().roles.some(r=>['teacher','admin'].includes(r))) throw new ApiError('FORBIDDEN','Раздел доступен преподавателю.');
    const valid=validateRequest(data);
    if(valid.audience==='free'&&!valid.demoSchedule) throw new ApiError('SCHEDULE_UNAVAILABLE','Расписание не подключено. Включите демонстрационный пример или выберите другой режим.');
    const id=globalThis.crypto.randomUUID();
    const available=this.state.groups.filter(g=>g.status==='active');
    const groupIds=valid.audience==='all'?available.map(g=>g.id):valid.audience==='free'?['g1','g3']:valid.groupIds;
    if(groupIds.some(id=>!available.some(g=>g.id===id))) throw new ApiError('VALIDATION_ERROR','Группа не найдена.');
    const e={...valid,id,groupIds,authorId:this.actorId,lifecycle:'active',needsRefill:false};
    this.state.requests.unshift(e);
    for(const groupId of groupIds) this.state.approvals.push({id:`${id}-${groupId}`,requestId:id,groupId,decision:'pending',decidedBy:null});
    this.save();return this.present(e);
  }
  async updateRequest(id,data){
    await this.pause();const e=this.request(id);
    if(!this.present(e).allowedActions.includes('edit')) throw new ApiError('FORBIDDEN','Редактирование недоступно.');
    // Changing schedule/audience after publication is intentionally unresolved.
    const valid=validateRequest({...e,...data});
    if(valid.limit!==null&&valid.limit<this.count(id)) throw new ApiError('VALIDATION_ERROR','Лимит меньше числа подтверждённых участников.',{limit:'Увеличьте лимит.'});
    Object.assign(e,{title:valid.title,description:valid.description,location:valid.location,limit:valid.limit});
    if(Object.prototype.hasOwnProperty.call(data,'limit'))this.promoteReserved(e);
    this.save();return this.present(e);
  }
  async changeLifecycle(id,action){
    await this.pause();const e=this.request(id);
    if(!this.present(e).allowedActions.includes(action)) throw new ApiError('FORBIDDEN','Действие недоступно.');
    e.lifecycle=action==='cancel'?'cancelled':'completed';this.save();return this.present(e);
  }
  async decideGroup(id,decision){
    await this.pause();const a=this.state.approvals.find(a=>a.id===id);
    if(!a||this.responsible(this.state.groups.find(g=>g.id===a.groupId))!==this.actorId) throw new ApiError('FORBIDDEN','Решение принимает ответственный группы.');
    if(!['approved','rejected'].includes(decision)||a.decision!=='pending'||this.request(a.requestId).lifecycle!=='active') throw new ApiError('STATE_CHANGED','Решение уже принято или заявка закрыта.');
    a.decision=decision;a.decidedBy=this.actorId;
    if(decision==='approved') for(const u of this.state.users.filter(u=>u.groupId===a.groupId&&u.active!==false&&u.roles.includes('student'))) this.state.invitations.push({id:`${a.requestId}-${u.id}`,requestId:a.requestId,userId:u.id,groupId:a.groupId,response:'pending'});
    this.save();return clone(a);
  }
  async respondInvitation(id,action){
    await this.pause();const i=this.state.invitations.find(i=>i.id===id);
    if(!i||i.userId!==this.actorId) throw new ApiError('FORBIDDEN','Приглашение недоступно.');
    const e=this.request(i.requestId);
    if(!['accept','reserve','decline','withdraw'].includes(action))throw new ApiError('VALIDATION_ERROR','Неизвестное действие.');
    if(e.lifecycle!=='active'||!this.state.approvals.some(a=>a.requestId===e.id&&a.groupId===i.groupId&&a.decision==='approved'))throw new ApiError('STATE_CHANGED','Приглашение больше недоступно.');
    if(this.eventEnded(e))throw new ApiError('EVENT_ENDED','Время мероприятия уже закончилось.');
    if(action!=='decline'&&this.eventStarted(e))throw new ApiError('EVENT_STARTED','Мероприятие уже началось. Запись и отмена участия недоступны.');
    const pendingAccept=action==='accept'&&i.response==='pending';
    if(pendingAccept&&this.scenario==='last_place'){this.scenario='normal';throw new ApiError('CAPACITY_FULL','Последнее место уже заняли. Обновите приглашения.');}
    if(pendingAccept&&this.scenario==='conflict'){this.scenario='normal';throw new ApiError('TIME_CONFLICT','В это время у вас уже подтверждено участие в другом мероприятии.');}
    if(action==='accept'&&i.response==='accepted') return this.presentInvite(i);
    if(action==='reserve'&&i.response==='reserved')return this.presentInvite(i);
    if(pendingAccept&&e.limit!==null&&this.count(e.id)>=e.limit) throw new ApiError('CAPACITY_FULL','Свободных мест больше нет.');
    const view=this.presentInvite(i);
    const explicitReserve=action==='reserve'&&i.response==='pending'&&e.lifecycle==='active'&&this.actor().active!==false&&this.actor().roles.includes('student')&&this.state.approvals.some(a=>a.requestId===e.id&&a.groupId===i.groupId&&a.decision==='approved');
    if(!explicitReserve&&!view.allowedActions.includes(action)) throw new ApiError('STATE_CHANGED','Состояние приглашения изменилось. Обновите список.');
    if(['accept','reserve'].includes(action)&&this.hasParticipationConflict(i))throw new ApiError('TIME_CONFLICT','У вас уже есть участие в это время.');
    if(action==='reserve'){
      i.response='reserved';i.reservedAt=this.reservationTime();this.promoteReserved(e);
      if(i.response==='reserved')this.notifyParticipant(i,'Вы в резерве',e.title+': место будет подтверждено автоматически, когда освободится.');
    }else if(action==='accept') {
      i.response='accepted';
      i.reservedAt=null;this.declineConflictingInvitations(i);
      if(e.limit!==null&&this.count(e.id)>=e.limit) e.needsRefill=false;
    } else if(action==='withdraw'){
      const wasAccepted=i.response==='accepted';i.response='withdrawn';i.reservedAt=null;
      if(wasAccepted){e.needsRefill=e.limit!==null;this.promoteReserved(e);}
    }else{i.response='declined';i.reservedAt=null;}
    this.save();return this.presentInvite(i);
  }
  requireAdmin(){if(!this.actor().roles.includes('admin')) throw new ApiError('FORBIDDEN','Требуются права администратора.');}
  async saveUser(data){
    await this.pause();this.requireAdmin();
    const existing=data.id?this.state.users.find(u=>u.id===data.id):null;
    if(data.id&&!existing)throw new ApiError('NOT_FOUND','Пользователь не найден.');
    const value={...existing,...data};
    if(typeof value.name!=='string'||!value.name.trim()||value.name.trim().length>120||typeof value.email!=='string'||value.email.length>254||!/^\S+@\S+\.\S+$/.test(value.email)||!Array.isArray(value.roles)||!value.roles.length)throw new ApiError('VALIDATION_ERROR','Укажите имя, корректный email и хотя бы одну роль.');
    if(value.roles.some(r=>!['teacher','curator','leader','student','admin'].includes(r))||new Set(value.roles).size!==value.roles.length)throw new ApiError('VALIDATION_ERROR','Выберите неповторяющиеся роли из списка.');
    if(value.roles.includes('leader')&&!value.roles.includes('student'))throw new ApiError('VALIDATION_ERROR','Староста должен оставаться студентом.');
    if(value.roles.includes('student')&&(value.roles.includes('teacher')||value.roles.includes('curator')))throw new ApiError('VALIDATION_ERROR','Студент не совмещает роли преподавателя и куратора.');
    if(value.roles.includes('student')&&!value.groupId)throw new ApiError('VALIDATION_ERROR','Студенту нужна учебная группа.');
    if(value.groupId&&!this.state.groups.some(g=>g.id===value.groupId))throw new ApiError('VALIDATION_ERROR','Группа не найдена.');
    const email=value.email.trim().toLowerCase();
    if(this.state.users.some(u=>u.id!==data.id&&u.email.toLowerCase()===email))throw new ApiError('VALIDATION_ERROR','Этот email уже используется.');
    if(existing&&this.state.groups.some(g=>(g.curatorId===existing.id&&!value.roles.includes('curator'))||(g.leaderId===existing.id&&(!value.roles.includes('leader')||!value.roles.includes('student')||value.groupId!==g.id))))throw new ApiError('VALIDATION_ERROR','Сначала измените назначение ответственного в группе.');
    if(existing&&!value.roles.includes('student')&&this.state.invitations.some(i=>i.userId===existing.id&&['accepted','reserved'].includes(i.response)&&this.request(i.requestId).lifecycle==='active'))throw new ApiError('VALIDATION_ERROR','Сначала отмените подтверждённое участие или выйдите из резерва активной заявки.');
    const user={id:existing?.id||globalThis.crypto.randomUUID(),name:value.name.trim(),email,roles:[...value.roles],groupId:value.groupId??null,active:existing?.active??true};
    if(existing)Object.assign(existing,user);else this.state.users.push(user);
    this.save();return clone(user);
  }
  async saveGroup(data){
    await this.pause();this.requireAdmin();
    const existing=data.id?this.state.groups.find(g=>g.id===data.id):null;
    if(data.id&&!existing)throw new ApiError('NOT_FOUND','Группа не найдена.');
    const input={...existing,...data};
    if(typeof input.name!=='string'||!input.name.trim()||input.name.trim().length>60)throw new ApiError('VALIDATION_ERROR','Введите название группы до 60 символов.');
    if(typeof (input.faculty??'')!=='string'||(input.faculty??'').length>160)throw new ApiError('VALIDATION_ERROR','Направление должно содержать до 160 символов.');
    if(this.state.groups.some(g=>g.id!==data.id&&g.name.toLowerCase()===input.name.trim().toLowerCase()))throw new ApiError('VALIDATION_ERROR','Группа с таким названием уже есть.');
    if(input.curatorId&&!this.state.users.some(u=>u.id===input.curatorId&&u.active!==false&&u.roles.includes('curator')))throw new ApiError('VALIDATION_ERROR','Выберите активного пользователя с ролью куратора.');
    if(existing?.status==='active'&&!input.leaderId)throw new ApiError('VALIDATION_ERROR','У действующей группы должен быть староста. Назначьте замену.');
    if(input.leaderId&&(!existing||!this.state.users.some(u=>u.id===input.leaderId&&u.active!==false&&u.roles.includes('leader')&&u.roles.includes('student')&&u.groupId===existing.id)))throw new ApiError('VALIDATION_ERROR','Староста должен быть активным студентом этой группы с ролью старосты.');
    const value={id:existing?.id||globalThis.crypto.randomUUID(),name:input.name.trim(),faculty:(input.faculty??'').trim(),curatorId:input.curatorId??null,leaderId:input.leaderId??null,status:input.leaderId?'active':'draft'};
    if(existing)Object.assign(existing,value);else this.state.groups.push(value);
    this.save();return clone(value);
  }
}
