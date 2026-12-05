import test from 'node:test';
import assert from 'node:assert/strict';
import {invitationCommand,reservationConfirmation,declineConfirmation,renderInvitationParticipation} from '../public/assets/js/invitation-ui.js';

const invitation=(extra={})=>({id:'i1',state:'full',response:'pending',request:{limit:1,participantCount:1,reservedCount:2},allowedActions:['reserve','decline'],...extra});

test('reserve, refusal and withdraw intents require confirmation before becoming API commands',()=>{
 assert.equal(invitationCommand('reserve'),null);
 assert.equal(invitationCommand('decline'),null);
 assert.equal(invitationCommand('withdraw'),null);
 assert.equal(invitationCommand('confirm-decline'),'decline');
 assert.equal(invitationCommand('confirm-reserve'),'reserve');
 assert.equal(invitationCommand('confirm-withdraw'),'withdraw');
 assert.equal(invitationCommand('accept'),'accept','an old accept is never silently changed to reserve');
 assert.equal(invitationCommand('toString'),null);
 assert.match(reservationConfirmation.text,/Основного места сейчас нет/);
 assert.match(reservationConfirmation.text,/автоматически/);
 assert.match(declineConfirmation.text,/После отказа повторно записаться на эту заявку нельзя/);
 assert.match(declineConfirmation.text,/встать в резерв/);
 assert.match(declineConfirmation.text,/На другие заявки это не повлияет/);
});

test('full invitation offers a reserve prompt instead of claiming a main place',()=>{
 const html=renderInvitationParticipation(invitation());
 assert.match(html,/data-action="reserve"/);assert.match(html,/отдельного подтверждения/);
 assert.doesNotMatch(html,/data-action="accept"|data-action="confirm-reserve"|Участие подтверждено/);
});

test('reserved view shows only own position and a distinct exit action',()=>{
 const html=renderInvitationParticipation(invitation({state:'reserved',response:'reserved',reservationPosition:2,allowedActions:['withdraw'],otherStudents:['PRIVATE OTHER PERSON']}));
 assert.match(html,/место в очереди 2/);assert.match(html,/Выйти из резерва/);assert.match(html,/Основное участие пока не подтверждено/);
 assert.doesNotMatch(html,/PRIVATE OTHER PERSON|data-action="reserve"|data-action="accept"/);
});

test('terminal or closed invitation cannot expose a new participation command',()=>{
 for(const state of ['declined','withdrawn','cancelled','completed']){
  const html=renderInvitationParticipation(invitation({state,response:state,allowedActions:[]}));
  assert.doesNotMatch(html,/data-action=/);
 }
 const accepted=renderInvitationParticipation(invitation({state:'accepted',response:'accepted',allowedActions:['withdraw']}));
 assert.match(accepted,/Отменить участие/);assert.doesNotMatch(accepted,/Выйти из резерва/);
 const expired=renderInvitationParticipation(invitation({state:'reserved',response:'reserved',allowedActions:[]}));
 assert.doesNotMatch(expired,/автоматически|data-action=/);
});

test('started participation relies on server actions and offers only refusal for an undecided invitation',()=>{
 for(const response of ['accepted','reserved']){
  const html=renderInvitationParticipation(invitation({state:response,response,allowedActions:[]}));
  assert.doesNotMatch(html,/data-action=|автоматически/);
  assert.match(html,/только до начала мероприятия/);
 }
 const pending=renderInvitationParticipation(invitation({state:'full',response:'pending',allowedActions:['decline']}));
 assert.match(pending,/data-action="decline"/);
 assert.doesNotMatch(pending,/data-action="accept"|data-action="reserve"|Войти в резерв можно/);
});

test('queue position and invitation id cannot inject markup',()=>{
 const html=renderInvitationParticipation(invitation({id:'" onclick="unsafe',state:'reserved',response:'reserved',reservationPosition:'<img src=x>',allowedActions:['withdraw']}));
 assert.doesNotMatch(html,/<img|data-id=""\s+onclick=/);assert.match(html,/data-id="&quot; onclick=&quot;unsafe"/);
});
