import test from 'node:test';
import assert from 'node:assert/strict';
import {renderRequestGroupPicker,filterRequestGroups} from '../public/assets/js/request-groups-ui.js';

const groups=[
 {id:'draft',name:'ПиБ-51',faculty:'Политехнический институт',status:'draft'},
 {id:'active',name:'ПС-31',faculty:'Педагогический институт',status:'active'},
];

test('request picker lists active groups before unavailable drafts without changing source order',()=>{
 const html=renderRequestGroupPicker(groups,['active']);
 assert(html.indexOf('value="active"')<html.indexOf('value="draft"'));
 assert.equal(groups[0].id,'draft');
 assert.match(html,/<input[^>]*value="active"[^>]*checked[^>]*>/);
 assert(!/<input[^>]*value="active"[^>]*disabled/.test(html));
 assert.match(html,/<input[^>]*value="draft"[^>]*disabled[^>]*>/);
 assert(html.includes('Черновик: сначала назначьте старосту'));
 assert(html.includes('Доступно для приглашения: <strong>1</strong>'));
 assert(html.includes('Черновиков: <strong>1</strong>'));
 assert(html.includes('после назначения старосты и активации группы'));
});

test('group metadata is escaped in content and search attributes',()=>{
 const attack='"<img src=x onerror=alert(1)>';
 const html=renderRequestGroupPicker([{id:attack,name:attack,faculty:attack,status:'draft'}]);
 assert(!html.includes('<img'));
 assert(html.includes('&quot;&lt;img'));
 assert(!html.includes('data-group-name=""'));
});

function picker(){
 const rows=groups.map(group=>({dataset:{groupName:`${group.name} ${group.faculty}`.toLocaleLowerCase('ru')},hidden:false}));
 const empty={hidden:true,textContent:''};
 const container={querySelectorAll:()=>rows,querySelector:()=>empty};
 return {rows,empty,container};
}

test('search finds disabled draft groups and filters existing rows without replacing the form',()=>{
 const {rows,empty,container}=picker();
 assert.equal(filterRequestGroups(container,'  ПИБ-51 '),1);
 assert.equal(rows[0].hidden,false);
 assert.equal(rows[1].hidden,true);
 assert.equal(empty.hidden,true);
 assert.equal(filterRequestGroups(container,'Педагогический'),1);
 assert.equal(rows[0].hidden,true);
 assert.equal(rows[1].hidden,false);
});

test('no search results are explained and clearing search restores both active and draft groups',()=>{
 const {rows,empty,container}=picker();
 assert.equal(filterRequestGroups(container,'несуществующая'),0);
 assert(rows.every(row=>row.hidden));
 assert.equal(empty.hidden,false);
 assert(empty.textContent.includes('Измените название или очистите поиск'));
 assert.equal(filterRequestGroups(container,''),2);
 assert.equal(empty.hidden,true);
 assert(rows.every(row=>!row.hidden));
});

test('a genuinely empty group directory has a different message from a failed search',()=>{
 const html=renderRequestGroupPicker([]);
 assert(html.includes('Доступно для приглашения: <strong>0</strong>'));
 assert.match(html,/<p class="field-note group-picker-empty"[^>]*>Группы пока не добавлены/);
 const empty={hidden:true,textContent:''};
 filterRequestGroups({querySelectorAll:()=>[],querySelector:()=>empty},'ПиБ');
 assert.equal(empty.hidden,false);
 assert(empty.textContent.includes('Обратитесь к администратору'));
});
