// node tests/mock-admin.mjs
import './test-browser.mjs';
import assert from 'node:assert/strict';
class Storage { #m=new Map();getItem(k){return this.#m.get(k)??null;}setItem(k,v){this.#m.set(k,String(v));}removeItem(k){this.#m.delete(k);}}
globalThis.localStorage=new Storage();globalThis.sessionStorage=new Storage();
const fixtures={objects:{objects:[{id:1,name:'Green Room',category:'Переговорная',category_id:1,capacity:8,area:24,image:'images/room1.jpg',description:'Переговорная',price_per_hour:800,min_duration:30}]},categories:{categories:[{id:1,name:'Переговорная',object_count:1}]},tariffs:{tariffs:[{id:1,object_id:1,name:'Стандартный',price_per_hour:800,min_duration:30}]},availability:{work_start:'09:00',work_end:'21:00',slot_duration:30,bookings:[{object_id:1,day_offset:1,start_time:'10:00',end_time:'11:00',status:'confirmed'}]}};
globalThis.fetch=async url=>({ok:true,json:async()=>({success:true,data:structuredClone(fixtures[url.pathname.split('/').pop().replace('.json','')])})});
const {API,getMoscowDate}=await import('../js/api.js');
const {Extra,allowedStatuses}=await import('../js/mock-admin-extra.js');
const {Admin}=await import('../js/mock-admin.js');
const {BOOKING_KEY,readBookings}=await import('../js/mock-store.js');
const check=msg=>console.log('PASS:',msg);
const user={full_name:'Тест Первый',email:'a@example.com',phone:'+79991234567',password:'DemoPass123!'},admin={email:'admin@example.com',password:'AdminTest123!'};
const u=await API.register(user);await API.login(user);
assert.throws(()=>Extra.getBookings(),/администратору/);assert.throws(()=>Extra.getUsers(),/администратору/);await assert.rejects(Extra.statistics(getMoscowDate(),getMoscowDate(2)),/администратору/);await assert.rejects(Extra.getLogs(),/администратору/);await assert.rejects(Extra.updateStatus(1,'cancelled'),/администратору/);await assert.rejects(Extra.setUserActive(u.id,false),/администратору/);check('Все новые методы закрыты для обычного пользователя');
const date=getMoscowDate(1),input={object_id:1,tariff_id:1,start_at:date+' 11:00:00',end_at:date+' 12:00:00',guest_count:4,contact_name:user.full_name,contact_email:user.email,contact_phone:user.phone,agreement:true};const b=await API.createBooking(input);await API.logout();const a=await API.login(admin);
assert.equal(Extra.getBookings({status:'confirmed',object_id:1,date}).length,1);assert.equal(Extra.getBookings({status:'cancelled'}).length,0);assert.equal(Extra.getBookings()[0].user_name,u.full_name);check('Фильтры и владелец бронирования');
const users=Extra.getUsers({search:'A@EXAMPLE',role:'user',status:'active'});assert.equal(users.length,1);assert.equal(users[0].booking_count,1);assert.equal(users[0].password_hash,undefined);assert.equal(users[0].salt,undefined);check('Поиск и фильтрация без хешей паролей');
let stats=await Extra.statistics(date,date);assert.equal(stats.bookings.confirmed,1);assert.equal(stats.finance.total_amount,800);assert.equal(stats.daily_statistics[0].booking_count,1);assert.equal(stats.popular_objects[0].booking_count,1);check('Статистика подтверждённых заказов');
await assert.rejects(Extra.updateStatus(b.id,'completed'),/Недопустимый/);await Extra.updateStatus(b.id,'cancelled','Отмена администратором');assert.equal(Extra.getBookings()[0].history.at(-1).new_status,'cancelled');await assert.rejects(Extra.updateStatus(b.id,'confirmed'),/Недопустимый/);assert.equal((await API.getAvailability(1,date)).slots.find(s=>s.start_time==='11:00').status,'available');check('Отмена администратором, история и освобождение времени');
stats=await Extra.statistics(date,date);assert.equal(stats.bookings.cancelled,1);assert.equal(stats.finance.total_amount,0);check('Отменённые заказы не входят в сумму');
await assert.rejects(Extra.setUserActive(a.id,false),/администратора/);await Extra.setUserActive(u.id,false);assert.equal(Extra.getUsers({status:'blocked'}).length,1);assert.equal(Extra.getBookings().length,1);await API.logout();await assert.rejects(API.login(user),/заблокирован/);check('Блокировка пользователя сохраняет заказы и запрещает вход');
await API.login(admin);await Extra.setUserActive(u.id,true);assert.equal(Extra.getUsers({status:'blocked'}).length,0);check('Разблокировка пользователя');
const old=getMoscowDate(-1),past={...b,id:123,start_at:old+' 11:00:00',end_at:old+' 12:00:00',status:'confirmed',history:[]};localStorage.setItem(BOOKING_KEY,JSON.stringify([...readBookings(),past]));assert.deepEqual(allowedStatuses(past),['completed']);await Extra.updateStatus(123,'completed');assert.equal((await Extra.statistics(old,old)).finance.completed_amount,800);check('Завершение прошедшего заказа');
const room=(await Admin.getState()).objects[0];await Admin.saveObject({...room,capacity:9},room.id);const logs=await Extra.getLogs();for(const type of ['register','login','logout','booking_create','booking_status_update','user_block','user_unblock','object_update'])assert.ok(logs.some(l=>l.action_type===type),type);assert.equal((await Extra.getLogs({action:'user_block'})).length,1);assert.ok(!JSON.stringify(logs).includes(user.password));check('Объединённый журнал и фильтр действий');
await assert.rejects(Extra.statistics(date,old),/период/);await assert.rejects(Extra.statistics('2026-02-31',date),/период/);check('Валидация периода');
await API.logout();await API.login(user);assert.equal((await API.getMyBookings()).bookings.find(x=>x.id===b.id).status,'cancelled');check('Пользователь видит изменение статуса администратором');
console.log('ALL CHECKS PASSED');
