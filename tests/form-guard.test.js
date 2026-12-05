import test from 'node:test';
import assert from 'node:assert/strict';
import {FormGuard,formSnapshot} from '../public/assets/js/form-guard.js';

test('editing and reverting a text value updates unsaved state',()=>{
 const guard=new FormGuard();let entries=[['title','Заявка'],['description','Описание']];
 guard.track('request-form',()=>entries);
 assert.equal(guard.dirty,false);
 entries=[['title','Заявка '],['description','Описание']];
 assert.equal(guard.dirty,true,'whitespace typed by the user is still an edit');
 entries=[['description','Описание'],['title','Заявка']];
 assert.equal(guard.dirty,false,'reverting fields clears dirty state regardless of field order');
});

test('multiple checkbox values detect additions, removals and duplicates',()=>{
 const guard=new FormGuard();let entries=[['roles','student'],['roles','leader']];
 guard.track('user-form',()=>entries);
 entries=[['roles','leader'],['roles','student']];assert.equal(guard.dirty,false);
 entries=[['roles','student']];assert.equal(guard.dirty,true);
 entries=[['roles','student'],['roles','leader'],['roles','admin']];assert.equal(guard.dirty,true);
 entries=[['roles','student'],['roles','leader'],['roles','leader']];assert.equal(guard.dirty,true);
});

test('cleared, missing, null and literal null values remain distinguishable',()=>{
 const states=[[],[['groupId','']],[['groupId',null]],[['groupId','null']]];
 assert.equal(new Set(states.map(formSnapshot)).size,states.length);
 const guard=new FormGuard();let entries=[['groupId','g1']];
 guard.track('user-form',()=>entries);entries=[['groupId','']];assert.equal(guard.dirty,true);
});

test('unchecked and checked controls with an empty value differ',()=>{
 const guard=new FormGuard();let entries=[];
 guard.track('feedback-form',()=>entries);
 entries=[['option','']];assert.equal(guard.dirty,true);
 entries=[];assert.equal(guard.dirty,false);
});

test('only approved ordinary editing forms are inspected',()=>{
 for(const formId of ['request-form','user-form','group-form','feedback-form']){
  const guard=new FormGuard();let entries=[['message','initial']];
  guard.track(formId,()=>entries);entries=[['message','changed']];assert.equal(guard.dirty,true,formId);
 }
 for(const formId of ['login-form','access-form','max-link-form','password-form','unknown-form']){
  const guard=new FormGuard();guard.track(formId,()=>{throw new Error('Secret form must not be read');});
  assert.equal(guard.dirty,false,formId);
 }
});

test('programmatic cleanup releases the form reader and clears unload protection',()=>{
 const guard=new FormGuard();let reads=0,entries=[['message','initial']];
 guard.track('feedback-form',()=>{reads++;return entries;});
 entries=[['message','changed']];assert.equal(guard.dirty,true);
 guard.clear();const lastReads=reads;
 assert.equal(guard.dirty,false);assert.equal(reads,lastReads,'a closed form is never inspected again');
});

test('new forms start with their own baseline and unguarded replacements clear old state',()=>{
 const guard=new FormGuard();let entries=[['name','Первая группа']];
 guard.track('group-form',()=>entries);entries=[['name','Изменено']];assert.equal(guard.dirty,true);
 guard.track('group-form',()=>[['name','Другая группа']]);assert.equal(guard.dirty,false);
 guard.track('login-form',()=>{throw new Error('Do not read credentials');});assert.equal(guard.dirty,false);
});
